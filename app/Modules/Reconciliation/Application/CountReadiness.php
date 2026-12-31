<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation\Application;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\OfflineTrust;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\BaseConnection;

/** All reads and transitions run under the same Tenant and Shop roots as posting. */
final class CountReadiness
{
    public function __construct(private BaseConnection $db, private ChangeSequenceService $changes) {}

    public static function sheetsEnabled(): bool
    {
        return in_array(ENVIRONMENT, ['development','testing'], true)
            && filter_var(env('offline.countPilot', false), FILTER_VALIDATE_BOOLEAN);
    }

    private function setup(): void
    {
        if (!$this->db->tableExists('sync_resolutions') || !$this->db->fieldExists('count_version', 'device_sync_cursors')) {
            throw new ApiException('COUNT_SETUP_REQUIRED', 'Finish the shop update before checking phones.', 503);
        }
    }

    private function changed(): never
    {
        throw new ApiException('COUNT_TARGET_CHANGED', 'Check all phones again. Refresh the records and pause each phone before counting.', 409);
    }

    private function devices(ShopContext $c, int $epoch): array
    {
        $this->setup();
        return $this->db->query("SELECT d.id,d.public_id,d.display_name,p.last_acknowledged_at,p.last_acknowledged_sequence,
            p.last_delivered_sequence,p.last_pushed_client_sequence,p.reported_pending,p.count_version,p.count_paused_at,
            p.count_position,p.count_sequence,
            (SELECT COUNT(*) FROM sync_receipts r WHERE r.tenant_id=d.tenant_id AND r.shop_id=d.shop_id
              AND r.registered_device_id=d.id) AS received,
            (SELECT COALESCE(MAX(client_sequence),0) FROM sync_receipts r WHERE r.tenant_id=d.tenant_id AND r.shop_id=d.shop_id
              AND r.registered_device_id=d.id) AS last_received,
            (SELECT COUNT(*) FROM sync_receipts r LEFT JOIN sync_resolutions s ON s.operation_id=r.operation_id
              WHERE r.tenant_id=d.tenant_id AND r.shop_id=d.shop_id AND r.registered_device_id=d.id
              AND r.sync_generation_id=? AND r.state IN ('REJECTED','NEEDS_ATTENTION') AND s.operation_id IS NULL) AS unresolved
            FROM registered_devices d LEFT JOIN device_sync_cursors p ON p.tenant_id=d.tenant_id AND p.shop_id=d.shop_id
              AND p.registered_device_id=d.id AND p.sync_generation_id=?
            WHERE d.tenant_id=? AND d.shop_id=? AND d.status='ACTIVE' ORDER BY d.public_id FOR UPDATE",
            [$epoch,$epoch,$c->tenantId,$c->shopId])->getResultArray();
    }

    private function requiredPosition(ShopContext $c, int $epoch, int $through): int
    {
        $row = $this->db->query('SELECT MAX(change_sequence) AS target FROM sync_changes
            WHERE sync_generation_id=? AND tenant_id=? AND (shop_id IS NULL OR shop_id=?) AND change_sequence<=?',
            [$epoch,$c->tenantId,$c->shopId,$through])->getRowArray();
        return (int)$row['target'];
    }

    private function problem(array $row, int $position, bool $fresh): ?string
    {
        if ($row['unresolved']) return 'Ask the owner to check the records sent by this phone.';
        if ($row['reported_pending'] === null || !$row['last_acknowledged_at']) return 'No confirmed report from this phone.';
        if ($row['reported_pending']) return 'Send all saved records first.';
        if (!$row['count_paused_at']) return 'Pause this phone in Shop devices.';
        if ($fresh && $row['count_paused_at'] < gmdate('Y-m-d H:i:s', time() - 300)) return 'Pause this phone again.';
        if ((string)$row['received'] !== (string)$row['last_received']
            || (string)$row['received'] !== (string)$row['last_pushed_client_sequence']
            || (string)$row['count_sequence'] !== (string)$row['last_pushed_client_sequence']
            || (string)$row['last_delivered_sequence'] !== (string)$row['last_acknowledged_sequence']
            || (int)$row['count_position'] < $position || (int)$row['last_acknowledged_sequence'] < $position) {
            return 'Refresh this phone and pause it again.';
        }
        return null;
    }

    private function snapshot(ShopContext $c, string $scope, string $id): array
    {
        $epoch = $this->changes->downloadBoundary();
        $rows = $this->devices($c, (int)$epoch['id']);
        $position = $this->requiredPosition($c,(int)$epoch['id'],(int)$epoch['position_value']);
        $items = [];
        foreach ($rows as $row) {
            $items[] = ['id'=>$row['public_id'], 'name'=>$row['display_name'],
                'problem'=>$this->problem($row, $position, true)];
        }
        $target = ['purpose'=>'count-start','tenant'=>$c->tenantId,'shop'=>$c->shopId,'user'=>$c->userId,
            'member'=>$c->membershipId,'id'=>$id,'scope'=>$scope,'generation'=>$epoch['generation_uuid'],
            'position'=>(string)$position,'digest'=>hash('sha256',json_encode([$rows,$items],JSON_THROW_ON_ERROR))];
        return [$items, $target, (string)$epoch['position_value']];
    }

    public function plan(ShopContext $c, string $scope, string $id, ReadinessProof $proof): array
    {
        [$items,$target] = $this->snapshot($c,$scope,$id);
        return ['devices'=>$items,'proof'=>$proof->encode($target)];
    }

    /** Validate even the excluded set against the exact list the reviewer saw. */
    public function verify(ShopContext $c, string $scope, string $id, ReadinessProof $proof, array $input, CommercialAccess $access): array
    {
        [$items,$target,$boundary] = $this->snapshot($c,$scope,$id);
        $submitted = $proof->decode(is_string($input['proof'] ?? null) ? $input['proof'] : '');
        unset($submitted['expires']);
        if ($target !== $submitted) $this->changed();
        $excluded = $input['exclude'] ?? [];
        if ($excluded instanceof \stdClass) $excluded = (array)$excluded;
        if (!is_array($excluded)) $this->changed();
        if ($excluded) {
            $c->requireOwner();
            $access->read($c, 'reconciliation.exclude_device');
            if (!$this->db->table('tenant_memberships')->where(['tenant_id'=>$c->tenantId,'id'=>$c->membershipId,
                'user_id'=>$c->userId,'status'=>'ACTIVE','role'=>'PRIMARY_OWNER'])->countAllResults()) {
                throw new ApiException('PERMISSION_DENIED', 'Only the shop owner can skip a phone.', 403);
            }
        }
        $reasons = [];
        foreach ($items as $item) {
            if (!$item['problem']) continue;
            if (!isset($excluded[$item['id']])) $this->changed();
            $reasons[$item['id']] = CashControlInput::text($excluded[$item['id']], 500);
        }
        if (count($excluded) !== count($reasons)) $this->changed();
        return [$boundary, $reasons];
    }

    public function requirePaused(ShopContext $c, array $control, int $device): void
    {
        $position = $this->requiredPosition($c,(int)$control['sync_generation_id'],(int)$control['cutoff_change_sequence']);
        foreach ($this->devices($c, (int)$control['sync_generation_id']) as $row) {
            if ((int)$row['id'] === $device && !$this->problem($row, $position, false)) return;
        }
        $this->changed();
    }

    public function transition(ShopContext $c, OfflineTrust $trust, ?string $cookie, array $input): array
    {
        CashControlInput::only($input, ['action','provision_id','marker','generation','version','cursor','sequence','pending']);
        [$device] = $trust->downloadScope($c,$cookie,CashControlInput::uuid($input['provision_id'] ?? null),
            CashControlInput::text($input['marker'] ?? null, 256));
        $epoch = $this->changes->downloadBoundary();
        $rows = array_column($this->devices($c,(int)$epoch['id']),null,'id');
        $row = $rows[$device['id']] ?? null;
        if (!$row || $row['count_version'] === null) $this->changed();
        $version = (string)$row['count_version'];
        $action = $input['action'] ?? null;
        if ($action === 'probe') return ['version'=>$version, 'generation'=>$epoch['generation_uuid']];
        if (($input['generation'] ?? null) !== $epoch['generation_uuid'] || ($input['version'] ?? null) !== $version) $this->changed();
        $fields = ['count_version'=>(int)$version + 1, 'count_paused_at'=>null,'count_position'=>null,'count_sequence'=>null];
        if ($action === 'release') {
            if ($this->db->table('reconciliation_sessions')->where(['tenant_id'=>$c->tenantId,'shop_id'=>$c->shopId,
                'control_kind'=>'STANDARD'])->whereIn('status',['COUNTING','COUNTS_COMMITTED','REVIEW'])->countAllResults()) {
                throw new ApiException('COUNT_ACTIVE','Finish or cancel all open checks before using saved shop records.',409);
            }
        } elseif ($action === 'pause') {
            if (($input['pending'] ?? null) !== 0 || ($input['cursor'] ?? null) !== (string)$row['last_acknowledged_sequence']
                || ($input['sequence'] ?? null) !== (string)$row['last_pushed_client_sequence']) $this->changed();
            $fields['count_paused_at'] = UtcTimestamp::now();
            $fields['count_position'] = $input['cursor'];
            $fields['count_sequence'] = $input['sequence'];
            $fields['reported_pending'] = 0;
            $fields['reported_at'] = $fields['count_paused_at'];
            if ($this->problem($fields + $row,$this->requiredPosition($c,(int)$epoch['id'],(int)$epoch['position_value']),true)) $this->changed();
        } else $this->changed();
        $this->db->table('device_sync_cursors')->where(['registered_device_id'=>$device['id'],
            'sync_generation_id'=>$epoch['id'],'tenant_id'=>$c->tenantId,'shop_id'=>$c->shopId])->update($fields);
        return ['action'=>$action,'device'=>$device['public_id']];
    }
}
