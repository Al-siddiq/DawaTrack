<?php

declare(strict_types=1);

namespace App\Modules\Device\Application;

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\{AuditActor, AuditAppendCommand, AuditCategory};
use App\Modules\Device\Infrastructure\DeviceQuery;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\{UtcTimestamp, Uuid};
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;

final class OfflineTrust
{
    private const RIGHTS = [
        'inventory.view', 'inventory.intake', 'inventory.adjust', 'customer.view', 'customer.manage',
        'customer.private', 'sale.view', 'sale.record', 'sale.price_override', 'debt.view',
        'debt.payment.record', 'debt.payment.allocate', 'financial.view', 'financial.record', 'reconciliation.count',
    ];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly CommercialAccess $access,
        private readonly AuditService $audit,
    ) {}

    public static function deadline(string $now, string $end): string
    {
        $limit = (new DateTimeImmutable($now, new DateTimeZone('UTC')))->modify('+72 hours')->format('Y-m-d H:i:s.u');
        if ($end <= $now) {
            throw new ApiException('READ_ONLY', 'Renew your plan before setting up offline access.', 403);
        }
        return min($limit, $end);
    }

    private function device(ShopContext $context, ?string $cookie, bool $lock): array
    {
        $device = (new DeviceQuery($this->db))->authenticated($context, $cookie, $lock);
        if (!$device || $device['status'] !== 'ACTIVE') {
            throw new ApiException('DEVICE_PROOF_REQUIRED', 'Ask the owner to register this device.', 409);
        }
        if (!$this->db->tableExists('offline_user_provisions')) {
            throw new ApiException('OFFLINE_SETUP_REQUIRED', 'Offline access is not available yet.', 503);
        }
        return $device;
    }

    private function rights(array $member, array $codes): array
    {
        return [
            'owner' => $member['role'] === 'PRIMARY_OWNER',
            'permissions' => $member['role'] === 'PRIMARY_OWNER' ? self::RIGHTS : array_values(array_intersect(self::RIGHTS, $codes)),
        ];
    }

    // Only opaque version markers are shared between users of this installation.
    public function status(ShopContext $context, ?string $cookie): array
    {
        $device = $this->device($context, $cookie, false);
        $rows = $this->db->query(
            "SELECT p.public_id,p.provision_version,p.permissions_snapshot_hash,p.membership_id,m.role,g.permission_code
             FROM offline_user_provisions p
             JOIN tenant_memberships m ON m.id=p.membership_id AND m.tenant_id=p.tenant_id AND m.user_id=p.user_id
             JOIN users u ON u.id=m.user_id
             LEFT JOIN membership_permission_grants g ON g.membership_id=m.id AND g.tenant_id=m.tenant_id AND g.revoked_at IS NULL
             WHERE p.registered_device_id=? AND p.tenant_id=? AND p.shop_id=? AND p.status='ACTIVE'
             AND m.status='ACTIVE' AND u.active=1 AND u.deleted_at IS NULL",
            [$device['id'], $context->tenantId, $context->shopId]
        )->getResultArray();
        $members = $codes = $markers = [];
        foreach ($rows as $row) {
            $members[$row['membership_id']] = $row;
            $codes[$row['membership_id']][] = $row['permission_code'];
        }
        foreach ($members as $id => $row) {
            $rights = $this->rights($row, $codes[$id]);
            if (hash_equals($row['permissions_snapshot_hash'], hash('sha256', json_encode($rights, JSON_THROW_ON_ERROR), true))) {
                $markers[] = self::marker($row);
            }
        }
        $plan = (new AccessGate($this->db))->evaluate($context->tenantId, $context->shopId);
        if (in_array($plan->mode, ['BLOCKED', 'CLOSED'], true)) {
            throw new ApiException($plan->mode, $plan->message, 403);
        }
        return ['markers' => $markers, 'server_time' => UtcTimestamp::now(), 'ends_at' => $plan->endsAt];
    }

    public function downloadScope(ShopContext $context, ?string $cookie, string $id, string $marker): array
    {
        return $this->confirmedProfile($context, $cookie, $id, $marker, true);
    }

    /** Only negotiate transport for earlier commands. Never authorise cached data or new entries. */
    public function exchangeDevice(ShopContext $context, ?string $cookie, string $id, string $marker): array
    {
        return $this->confirmedProfile($context, $cookie, $id, $marker, false)[0];
    }

    private function confirmedProfile(ShopContext $context, ?string $cookie, string $id, string $marker, bool $fresh): array
    {
        $device = $this->device($context, $cookie, true);
        $row = $this->db->table('offline_user_provisions')->where([
            'tenant_id' => $context->tenantId, 'shop_id' => $context->shopId,
            'registered_device_id' => $device['id'], 'membership_id' => $context->membershipId,
            'user_id' => $context->userId, 'public_id' => $id, 'status' => 'ACTIVE',
        ])->get()->getRowArray();
        if (!$row || self::marker($row) !== $marker || ($fresh && $row['offline_authorized_until'] <= UtcTimestamp::now())) {
            throw new ApiException('PROVISION_CHANGED', 'Check your offline PIN settings online.', 409);
        }
        $member = $this->db->table('tenant_memberships')->where('id', $context->membershipId)->get()->getRowArray();
        $codes = $this->db->table('membership_permission_grants')->where([
            'membership_id' => $context->membershipId, 'tenant_id' => $context->tenantId, 'revoked_at' => null,
        ])->get()->getResultArray();
        $rights = $this->rights($member, array_column($codes, 'permission_code'));
        if (!hash_equals($row['permissions_snapshot_hash'], hash('sha256', json_encode($rights, JSON_THROW_ON_ERROR), true))
            || !$this->db->table('users')->where(['id' => $context->userId, 'active' => 1, 'deleted_at' => null])->countAllResults()) {
            throw new ApiException('PROVISION_CHANGED', 'Check your access online.', 409);
        }
        return [$device, $rights['permissions']];
    }

    private static function marker(array $row): string
    {
        return hash('sha256', $row['public_id'] . ':' . $row['provision_version']);
    }

    public function issue(ShopContext $context, ?string $cookie, ?string $expected): array
    {
        return $this->access->mutate($context, [], function () use ($context, $cookie, $expected): array {
            $device = $this->device($context, $cookie, true);
            $member = $this->db->table('tenant_memberships')->where('id', $context->membershipId)->get()->getRowArray();
            $codes = $this->db->table('membership_permission_grants')->where([
                'membership_id' => $context->membershipId, 'tenant_id' => $context->tenantId, 'revoked_at' => null,
            ])->get()->getResultArray();
            $rights = $this->rights($member, array_column($codes, 'permission_code'));
            $row = $this->db->query('SELECT * FROM offline_user_provisions WHERE registered_device_id=? AND membership_id=? FOR UPDATE',
                [$device['id'], $context->membershipId])->getRowArray();
            if ($expected !== null && (!$row || $row['public_id'] !== $expected)) {
                throw new ApiException('PROVISION_CHANGED', 'Check your account and this device before trying again.', 409);
            }
            $now = UtcTimestamp::now();
            $plan = (new AccessGate($this->db))->evaluate($context->tenantId, $context->shopId, $now);
            $until = self::deadline($now, $plan->endsAt ?? '');
            $master = (string) config('Encryption')->key;
            if (strlen($master) < 32) {
                throw new ApiException('OFFLINE_SETUP_REQUIRED', 'Offline access needs server setup.', 503);
            }
            $fields = [
                'public_id' => $row['public_id'] ?? Uuid::v4(),
                'tenant_id' => $context->tenantId, 'shop_id' => $context->shopId,
                'registered_device_id' => (int) $device['id'], 'membership_id' => $context->membershipId,
                'user_id' => $context->userId, 'status' => 'ACTIVE', 'revoked_at' => null,
                'provision_version' => (int) ($row['provision_version'] ?? 0) + 1,
                'validated_at' => $now, 'offline_authorized_until' => $until, 'updated_at' => $now,
            ];
            if ($row && $row['status'] === 'REVOKED' && isset($row['minimum_valid_version'])) {
                $fields['minimum_valid_version'] = $fields['provision_version'];
            }
            $claims = ['purpose' => 'offline-v1', 'device' => $device['public_id'], 'rights' => $rights] + $fields;
            $fields['permissions_snapshot_hash'] = hash('sha256', json_encode($rights, JSON_THROW_ON_ERROR), true);
            $table = $this->db->table('offline_user_provisions');
            if ($row) {
                $table->where('id', $row['id'])->update($fields);
            } else {
                $table->insert($fields + ['created_at' => $now]);
            }
            $actor = AuditActor::tenantDevice($context->userId, $context->membershipId, $context->tenantId, $context->shopId, (int) $device['id']);
            if ($row && $row['status'] === 'ACTIVE' && $row['offline_authorized_until'] <= $now) {
                $this->audit->append(new AuditAppendCommand($actor, 'device.offline_expired', AuditCategory::SYNC,
                    'registered_device', $device['public_id'], 'Previous offline period ended.', ['ended_at' => $row['offline_authorized_until']]));
            }
            $this->audit->append(new AuditAppendCommand($actor, $row ? 'device.offline_renewed' : 'device.offline_issued',
                AuditCategory::SYNC, 'registered_device', $device['public_id'], 'Account confirmed for offline access.',
                ['provision_id' => $fields['public_id'], 'version' => $fields['provision_version'], 'until' => $until]));

            // Reauthentication recovers the same profile key, without receiving the local PIN.
            return [
                'id' => $fields['public_id'], 'marker' => self::marker($fields),
                'device' => $device['public_id'], 'version' => (string) $fields['provision_version'],
                'server_time' => $now, 'until' => $until, 'rights' => $rights,
                'evidence' => base64_encode(service('encrypter')->encrypt(json_encode($claims, JSON_THROW_ON_ERROR))),
                'profile_key' => base64_encode(hash_hkdf('sha256', $master, 32, 'DawaTrack/offline/profile/v1/' . $fields['public_id'])),
            ];
        });
    }

    // The administrative caller owns the transaction and its causal Audit event.
    public static function invalidate(BaseConnection $db, int $deviceId, string $now): void
    {
        self::invalidateScope($db, 'registered_device_id', $deviceId, $now);
    }

    public static function invalidateScope(BaseConnection $db, string $field, int $id, ?string $now = null): void
    {
        if (!in_array($field, ['registered_device_id', 'membership_id', 'tenant_id', 'shop_id', 'user_id'], true) || $id < 1) {
            throw new \InvalidArgumentException('Invalid offline grant scope.');
        }
        $now ??= UtcTimestamp::now();
        if ($db->tableExists('offline_user_provisions')) {
            $db->table('offline_user_provisions')->where([$field => $id, 'status' => 'ACTIVE'])
                ->update(['status' => 'REVOKED', 'revoked_at' => $now, 'updated_at' => $now]);
        }
    }
}
