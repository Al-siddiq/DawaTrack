<?php

declare(strict_types=1);

namespace App\Modules\Device\Infrastructure;

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\Database\BaseConnection;

final class DeviceQuery
{
    public function __construct(private readonly BaseConnection $database) {}

    /** READ_ONLY may inspect; host/membership and Device credential are independent authority. */
    public function requireRead(ShopContext $context, bool $owner = false): void
    {
        $member = $this->database->table('tenant_memberships')->where([
            'id' => $context->membershipId, 'tenant_id' => $context->tenantId,
            'user_id' => $context->userId, 'status' => 'ACTIVE',
        ])->get()->getRowArray();
        if (!$member || ($owner && $member['role'] !== 'PRIMARY_OWNER')) {
            throw new ApiException('PERMISSION_DENIED', 'Active Shop authority is required for this Device action.', 403);
        }
        $access = (new AccessGate($this->database))->evaluate($context->tenantId, $context->shopId);
        if (in_array($access->mode, ['BLOCKED', 'CLOSED'], true)) {
            throw new ApiException($access->mode, $access->message, 403);
        }
        (new DeviceSchema($this->database))->requireReady();
    }

    public function history(ShopContext $context, int $page, int $perPage): array
    {
        $this->requireRead($context, true);
        return $this->scopedPage($context->tenantId, $context->shopId, $page, $perPage, true);
    }

    /** Caller establishes Platform or Owner authority and checks schema before reading. */
    public function scopedPage(int $tenantId, int $shopId, int $page, int $perPage = 20, bool $owner = false): array
    {
        $where = ['tenant_id' => $tenantId, 'shop_id' => $shopId];
        $total = $this->database->table('registered_devices')->where($where)->countAllResults();
        $rows = $this->database->table('registered_devices')->where($where)
            ->select('id, public_id, display_name, status, registered_at, last_seen_at, last_validated_at, revoked_at, revocation_reason, updated_at')
            ->orderBy('registered_at', 'DESC')->orderBy('id', 'DESC')->get($perPage, ($page - 1) * $perPage)->getResultArray();
        return ['devices' => array_map(self::safe(...), $this->progress($tenantId, $shopId, $rows, $owner)), 'pagination' => [
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage),
        ]];
    }

    /** Health only. Never join command evidence, free text or reviewer identities here. */
    private function progress(int $tenantId, int $shopId, array $rows, bool $owner): array
    {
        if (!$rows || !$this->database->tableExists('sync_resolutions')
            || !$this->database->fieldExists('reported_at', 'device_sync_cursors')) return $rows;
        $epoch = $this->database->table('sync_generations')->where('status', 'ACTIVE')->get(2)->getResultArray();
        if (count($epoch) !== 1) return $rows;
        $ids = array_column($rows, 'id');
        $cursors = $this->database->table('device_sync_cursors')->where(['tenant_id'=>$tenantId,'shop_id'=>$shopId,
            'sync_generation_id'=>$epoch[0]['id']])->whereIn('registered_device_id',$ids)->get()->getResultArray();
        $progress = array_column($cursors, null, 'registered_device_id');
        $open = [];
        if ($owner) {
            $counts = $this->database->table('sync_receipts r')->select('r.registered_device_id, COUNT(*) AS total')
                ->join('sync_resolutions s','s.operation_id=r.operation_id','left')
                ->where(['r.tenant_id'=>$tenantId,'r.shop_id'=>$shopId,'r.sync_generation_id'=>$epoch[0]['id'],'s.operation_id'=>null])
                ->whereIn('r.state',['REJECTED','NEEDS_ATTENTION'])->whereIn('r.registered_device_id',$ids)
                ->groupBy('r.registered_device_id')->get()->getResultArray();
            $open = array_column($counts, 'total', 'registered_device_id');
        }
        foreach ($rows as &$row) {
            $cursor = $progress[$row['id']] ?? null;
            if (!$cursor) continue;
            $row['progress'] = ['downloaded_at'=>$cursor['last_pull_at'], 'acknowledged_at'=>$cursor['last_acknowledged_at'],
                'reported_at'=>$cursor['reported_at'], 'pending'=>$cursor['reported_pending'] === null ? null : (int)$cursor['reported_pending'],
                'awaiting_ack'=>!$cursor['last_acknowledged_at'] ||
                    (string)$cursor['last_delivered_sequence'] !== (string)$cursor['last_acknowledged_sequence']];
            if ($owner) $row['progress']['open'] = (int)($open[$row['id']] ?? 0);
        }
        return $rows;
    }

    /** A permanent UUID alone is never proof. Return null for malformed/foreign/unknown proof. */
    public function authenticated(ShopContext $context, ?string $cookie, bool $locking = false): ?array
    {
        if ($cookie === null || !preg_match('/^([0-9a-f-]{36})\.([A-Za-z0-9_-]{43})$/D', $cookie, $parts)
            || !\App\Support\Uuid::isV4($parts[1])) {
            return null;
        }
        $row = $this->database->query(
            'SELECT * FROM registered_devices WHERE tenant_id=? AND shop_id=? AND public_id=?' . ($locking ? ' FOR UPDATE' : ''),
            [$context->tenantId, $context->shopId, $parts[1]],
        )->getRowArray();
        if (!$row || !hash_equals((string) $row['credential_hash'], hash('sha256', $parts[2]))) {
            return null;
        }
        return $row;
    }

    /** Explicit allowlist; credential_hash, internal IDs and installation UUID never leave the server. */
    public static function safe(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'public_id', 'display_name', 'status', 'registered_at', 'last_seen_at', 'last_validated_at',
            'revoked_at', 'revocation_reason', 'updated_at', 'progress',
        ]));
    }
}
