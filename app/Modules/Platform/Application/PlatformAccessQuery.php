<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application;

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\Device\Infrastructure\{DeviceQuery, DeviceSchema};
use App\Modules\TenantShop\Application\PlatformAccessReview;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\BaseConnection;

final readonly class PlatformAccessQuery
{
    public function __construct(private BaseConnection $db) {}

    public function find(string $tenant, array $filters): array
    {
        if (array_diff(array_keys($filters), ['page', 'history_page'])) {
            throw new ApiException('VALIDATION_FAILED', 'Use the device and history page numbers only.', 422);
        }
        $page = $this->page($filters['page'] ?? '1');
        $historyPage = $this->page($filters['history_page'] ?? '1');
        $review = PlatformAccessReview::read($this->db, $tenant);
        $tid = (int) $review->tenant['id'];
        $sid = (int) $review->shop['id'];
        $now = UtcTimestamp::now();
        $access = (new AccessGate($this->db))->evaluate($tid, $sid, $now);
        $history = $this->db->table('audit_events')->select('action_code, reason, occurred_at')
            ->where(['tenant_id' => $tid, 'actor_membership_id' => null, 'category' => 'TENANT'])
            ->groupStart()
                ->groupStart()->where(['shop_id' => null, 'resource_type' => 'tenant', 'resource_public_id' => $review->tenant['public_id']])->groupEnd()
                ->orGroupStart()->where(['shop_id' => $sid, 'resource_type' => 'shop', 'resource_public_id' => $review->shop['public_id']])->groupEnd()
            ->groupEnd()
            ->whereIn('action_code', ['tenant.suspend', 'tenant.reactivate', 'tenant.close', 'shop.deactivate', 'shop.reactivate'])
            ->orderBy('occurred_at', 'DESC')->orderBy('id', 'DESC')
            ->get(21, ($historyPage - 1) * 20)->getResultArray();

        $devices = null;
        try {
            (new DeviceSchema($this->db))->requireReady();
            $devices = (new DeviceQuery($this->db))->scopedPage($tid, $sid, $page);
        } catch (ApiException $exception) {
            if ($exception->errorCode !== 'DEVICE_SETUP_REQUIRED') {
                throw $exception;
            }
        }

        $generation = $this->db->table('sync_generations')->select('id, generation_uuid, activated_at')
            ->where('status', 'ACTIVE')->get(2)->getResultArray();
        $current = count($generation) === 1 ? $generation[0] : null;
        $available = $current && $this->db->tableExists('sync_changes');
        $change = $available ? $this->db->table('sync_changes')->select('changed_at')
            ->where(['sync_generation_id' => $current['id'], 'tenant_id' => $tid])
            ->groupStart()->where('shop_id', null)->orWhere('shop_id', $sid)->groupEnd()
            ->orderBy('change_sequence', 'DESC')->get(1)->getRowArray() : null;
        $decisions = null;
        if ($this->db->tableExists('reconciliation_device_acknowledgements')) {
            $decisions = ['ACKNOWLEDGED' => 0, 'EXCLUDED' => 0];
            foreach ($this->db->table('reconciliation_device_acknowledgements')
                ->select('readiness_status, COUNT(*) AS total')->where(['tenant_id' => $tid, 'shop_id' => $sid])
                ->groupBy('readiness_status')->get()->getResultArray() as $row) {
                $decisions[$row['readiness_status']] = (int) $row['total'];
            }
        }

        return [
            'as_of' => $now, 'version' => $review->version(),
            'tenant_public_id' => $review->tenant['public_id'], 'shop_public_id' => $review->shop['public_id'],
            'tenant_status' => $review->tenant['status'], 'shop_status' => $review->shop['status'],
            'access' => $access->message,
            'history' => array_slice($history, 0, 20), 'history_page' => $historyPage, 'has_more' => count($history) > 20,
            'inventory' => $devices, 'generation' => $current['generation_uuid'] ?? null,
            'generation_started_at' => $current['activated_at'] ?? null, 'changes_available' => $available,
            'last_change_at' => $change['changed_at'] ?? null, 'check_decisions' => $decisions,
        ];
    }

    private function page(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,5}$/D', $value)) {
            throw new ApiException('VALIDATION_FAILED', 'Choose a valid page.', 422);
        }
        return (int) $value;
    }
}
