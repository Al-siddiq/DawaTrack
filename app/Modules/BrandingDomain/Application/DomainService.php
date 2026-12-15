<?php

declare(strict_types=1);

namespace App\Modules\BrandingDomain\Application;

use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditActor;
use App\Modules\Audit\Domain\AuditAppendCommand;
use App\Modules\Audit\Domain\AuditCategory;
use App\Support\Uuid;
use App\Support\SensitiveReason;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\Sync\Domain\ChangeCommand;
use App\Modules\Sync\Domain\ChangeKind;
use CodeIgniter\Database\BaseConnection;
use DomainException;
use App\Exceptions\ApiException;
use App\Support\UtcTimestamp;
use Throwable;

final class DomainService
{
    public function __construct(
        private BaseConnection $db,
        private AuditService $audit,
        private ?HostnamePolicy $policy = null,
    ) {
        $this->policy ??= new HostnamePolicy();
    }

    public function requestCustom(int $tenantId, int $shopId, string $input, int $ownerId, ?int $membershipId = null): array
    {
        $hostname = $this->policy->normalize($input);
        $token = bin2hex(random_bytes(32));
        $publicId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s.u');
        $this->db->transException(true)->transBegin();
        try {
            $this->db->table('shop_domains')->insert(['public_id'=>$publicId,'tenant_id'=>$tenantId,'shop_id'=>$shopId,'hostname'=>$hostname,'domain_type'=>'CUSTOM','verification_status'=>'PENDING','is_active'=>0,'is_primary'=>0,'verification_method'=>'DNS_TXT','verification_token_hash'=>hash('sha256',$token,true),'verification_reference'=>$this->policy->recordName($hostname),'certificate_status'=>'PENDING','created_by_admin_user_id'=>null,'updated_by_user_id'=>$ownerId,'created_at'=>$now,'updated_at'=>$now]);
            $this->record($tenantId,$shopId,$ownerId,$membershipId,'domain.requested',$publicId,'Custom domain requested',['hostname'=>$hostname,'record_name'=>$this->policy->recordName($hostname)]);
            (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand($tenantId, $shopId, 'shop_domain', $publicId)]);
            if (! $this->db->transCommit()) {
                throw new DomainException('The domain change could not be saved.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
        return $this->challengeResponse($publicId,$hostname,$token);
    }

    public function rotate(int $tenantId, int $shopId, string $publicId, int $ownerId, int $membershipId): array
    {
        $this->db->transException(true)->transBegin();
        try {
            $domain=$this->db->query('SELECT * FROM shop_domains WHERE tenant_id = ? AND shop_id = ? AND public_id = ? FOR UPDATE', [$tenantId,$shopId,$publicId])->getRowArray();
            if($domain===null){throw new ApiException('RESOURCE_NOT_FOUND','Domain not found.',404);}
            if($domain['domain_type']!=='CUSTOM'||$domain['is_active']||$domain['verification_status']==='VERIFIED'){throw new ApiException('DOMAIN_STATE_CONFLICT','Only an unverified inactive custom address can receive a new value.',409);}
            $token=bin2hex(random_bytes(32)); $now=gmdate('Y-m-d H:i:s.u');
            $this->db->table('shop_domains')->where('id',$domain['id'])->update(['verification_status'=>'PENDING','certificate_status'=>'PENDING','verification_token_hash'=>hash('sha256',$token,true),'verified_at'=>null,'verified_by_admin_user_id'=>null,'updated_by_user_id'=>$ownerId,'updated_at'=>$now]);
            $this->record($tenantId,$shopId,$ownerId,$membershipId,'domain.challenge_rotated',$publicId,'DNS ownership challenge rotated');
            (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand($tenantId, $shopId, 'shop_domain', $publicId)]);
            if (! $this->db->transCommit()) {
                throw new DomainException('The domain change could not be saved.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
        return $this->challengeResponse($publicId,$domain['hostname'],$token);
    }

    public function verify(array $domain, ?AuditActor $actor = null): bool
    {
        if ($domain['domain_type'] !== 'CUSTOM' || $domain['verification_status'] === 'VERIFIED') {
            return $domain['verification_status'] === 'VERIFIED';
        }

        $query = new DomainQuery($this->db);
        $deadline = $query->deadline((int) $domain['tenant_id'], (int) $domain['shop_id'], $domain['public_id']);
        if (! $deadline || UtcTimestamp::now() >= $deadline) {
            throw new DomainException('This setup value has expired. Get a new value and update the DNS record.');
        }
        $recordName = $domain['verification_reference'] ?: $this->policy->recordName($domain['hostname']);
        $records = @dns_get_record($recordName, DNS_TXT);
        if ($records === false) {
            throw new DomainException('DNS lookup failed; verification can be retried.');
        }

        $matched = false;
        foreach ($records as $record) {
            $value = $record['txt'] ?? implode('', $record['entries'] ?? []);
            if (is_string($value) && hash_equals($domain['verification_token_hash'], hash('sha256', $value, true))) {
                $matched = true;
                break;
            }
        }
        if (! $matched) {
            return false;
        }

        $this->db->transException(true)->transBegin();
        try {
            $locked = $this->db->query('SELECT verification_token_hash FROM shop_domains WHERE id=? AND tenant_id=? AND shop_id=? FOR UPDATE',
                [$domain['id'], $domain['tenant_id'], $domain['shop_id']])->getRowArray();
            $now = UtcTimestamp::now();
            if (! $locked || $now >= $deadline || ! hash_equals($domain['verification_token_hash'], (string) $locked['verification_token_hash'])) {
                throw new DomainException('The setup value expired or changed. Check the latest value.');
            }
            $this->db->table('shop_domains')->where([
                'id' => $domain['id'],
                'verification_status' => 'PENDING',
                'verification_token_hash' => $domain['verification_token_hash'],
            ])->update([
                'verification_status' => 'VERIFIED',
                'verification_token_hash' => null,
                'verified_at' => $now,
                'verified_by_admin_user_id' => null,
                'updated_by_user_id' => $actor?->userId ?? $domain['updated_by_user_id'],
                'updated_at' => $now,
            ]);
            if ($this->db->affectedRows() !== 1) {
                throw new DomainException('Domain verification state changed before completion.');
            }
            $this->audit->append(new AuditAppendCommand(
                actor: $actor ?? AuditActor::system((int) $domain['tenant_id'], (int) $domain['shop_id']),
                actionCode: 'domain.verified',
                category: AuditCategory::TENANT,
                resourceType: 'shop_domain',
                resourcePublicId: $domain['public_id'],
                reason: 'DNS TXT ownership challenge matched',
            ));
            (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand((int) $domain['tenant_id'], (int) $domain['shop_id'], 'shop_domain', $domain['public_id'])]);
            if (! $this->db->transCommit()) {
                throw new DomainException('The domain change could not be saved.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }

        return true;
    }

    public function transition(string $id, int $actor, string $command, array $input): void
    {
        if (($input['confirmed'] ?? null) !== true || ! is_string($input['review'] ?? null)
            || ! is_string($input['reason'] ?? null) || ($command === 'tls' && ! is_bool($input['ready'] ?? null))) {
            throw new ApiException('VALIDATION_FAILED', 'Review the address, give a reason and confirm the change.', 422);
        }
        $reason = SensitiveReason::require($input['reason']);
        $scope = $this->db->table('shop_domains')->select('tenant_id,shop_id')->where('public_id', $id)->get()->getRowArray();
        if (! $scope) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Address not found.', 404);
        }
        $tenant = (int) $scope['tenant_id'];
        $shop = (int) $scope['shop_id'];
        $this->db->transException(true)->transBegin();
        try {
            $root = $this->db->query('SELECT id FROM shops WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant, $shop])->getRowArray();
            $rows = $this->db->query('SELECT id,public_id,hostname,domain_type,verification_status,certificate_status,
                is_active,is_primary,updated_at FROM shop_domains WHERE tenant_id=? AND shop_id=? ORDER BY id FOR UPDATE',
                [$tenant, $shop])->getResultArray();
            $target = array_column($rows, null, 'public_id')[$id] ?? null;
            $primary = array_values(array_filter($rows, static fn ($row) => $row['is_primary'] && $row['is_active']));
            $fallbacks = array_values(array_filter($rows, static fn ($row) => $row['domain_type'] === 'PLATFORM_SUBDOMAIN'
                && $row['is_active'] && $row['verification_status'] === 'VERIFIED' && $row['certificate_status'] === 'ACTIVE'));
            $fallback = count($fallbacks) === 1 ? $fallbacks[0] : null;
            if (! $root || ! $target || count($primary) !== 1) {
                throw new DomainException('Check the main shop address before continuing.');
            }
            $main = $primary[0];
            if (! hash_equals(DomainQuery::review($target, $main['public_id'], $fallback['hostname'] ?? null), $input['review'])) {
                throw new DomainException('The address settings changed. Reload and review them again.');
            }

            $now = UtcTimestamp::now();
            $custom = $target['domain_type'] === 'CUSTOM';
            $ready = $target['verification_status'] === 'VERIFIED' && $target['certificate_status'] === 'ACTIVE';
            $changes = [];
            $save = function (array $row, array $values, string $action) use (&$changes, $actor, $tenant, $shop, $reason, $now): void {
                $this->db->table('shop_domains')->where('id', $row['id'])->update($values + [
                    'updated_at' => $now, 'updated_by_user_id' => $actor,
                ]);
                $this->audit->append(new AuditAppendCommand(
                    actor: AuditActor::platformUser($actor, $tenant, $shop),
                    actionCode: $action, category: AuditCategory::TENANT,
                    resourceType: 'shop_domain', resourcePublicId: $row['public_id'],
                    reason: $reason, metadata: ['hostname' => $row['hostname']] + $values,
                ));
                $kind = ($values['is_active'] ?? 1) === 0 ? ChangeKind::DEACTIVATE : ChangeKind::UPSERT;
                $changes[] = new ChangeCommand($tenant, $shop, 'shop_domain', $row['public_id'], $kind);
            };

            switch ($command) {
                case 'tls':
                    if (! $custom || $target['verification_status'] !== 'VERIFIED') {
                        throw new DomainException('Verify ownership before recording the secure connection.');
                    }
                    $status = $input['ready'] ? 'ACTIVE' : 'FAILED';
                    if ($target['certificate_status'] === $status) {
                        throw new DomainException('This status has already been recorded.');
                    }
                    $values = ['certificate_status' => $status];
                    if (! $input['ready'] && $target['is_active']) {
                        if ($target['is_primary'] && ! $fallback) {
                            throw new DomainException('No healthy platform address is available. Contact support immediately. No change was saved.');
                        }
                        $values += ['is_active' => 0, 'is_primary' => 0, 'deactivated_at' => $now];
                    }
                    $save($target, $values, $input['ready'] ? 'domain.tls_ready' : 'domain.tls_failed');
                    if (! $input['ready'] && $target['is_primary']) {
                        $save($fallback, ['is_primary' => 1], 'domain.platform_fallback');
                    }
                    break;
                case 'activate':
                    if (! $custom || ! $ready || $target['is_active']) {
                        throw new DomainException('Only an inactive verified address with a ready secure connection can be activated.');
                    }
                    $save($target, ['is_active' => 1, 'activated_at' => $now, 'deactivated_at' => null], 'domain.activated');
                    break;
                case 'primary':
                case 'fallback':
                    if (! $ready || ! $target['is_active'] || $target['is_primary']
                        || ($command === 'fallback' ? ($fallback['public_id'] ?? null) !== $id : ! $custom)) {
                        throw new DomainException('Select another active, verified address with a working secure connection.');
                    }
                    $save($main, ['is_primary' => 0], 'domain.primary_removed');
                    $save($target, ['is_primary' => 1], $custom ? 'domain.primary_switched' : 'domain.platform_fallback');
                    break;
                case 'deactivate':
                    if (! $custom || ! $target['is_active'] || $target['is_primary']) {
                        throw new DomainException('Only an active secondary custom address can be stopped.');
                    }
                    $save($target, ['is_primary' => 0, 'is_active' => 0, 'deactivated_at' => $now], 'domain.deactivated');
                    break;
                default:
                    throw new DomainException('Unknown address change.');
            }
            (new ChangeSequenceService($this->db, service('requestContext')))->publish($changes);
            if (! $this->db->transCommit()) {
                throw new DomainException('The address change could not be saved.');
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }

    private function challengeResponse(string $id,string $host,string $token):array{return ['public_id'=>$id,'hostname'=>$host,'dns_record_name'=>$this->policy->recordName($host),'dns_record_type'=>'TXT','dns_record_value'=>$token];}
    private function record(
        int $tenantId,
        int $shopId,
        int $userId,
        ?int $membershipId,
        string $action,
        string $resourcePublicId,
        string $reason,
        array $metadata = [],
    ): void
    {
        if ($membershipId === null) {
            throw new DomainException('Tenant Audit authority is incomplete.');
        }
        $this->audit->append(new AuditAppendCommand(
            actor: AuditActor::tenantUser($userId, $membershipId, $tenantId, $shopId),
            actionCode: $action,
            category: AuditCategory::TENANT,
            resourceType: 'shop_domain',
            resourcePublicId: $resourcePublicId,
            reason: $reason,
            metadata: $metadata,
        ));
    }
}
