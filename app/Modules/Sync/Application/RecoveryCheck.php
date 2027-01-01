<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Modules\Device\Application\{DeviceInput, OfflineTrust};
use App\Modules\Reconciliation\Application\ControlScopeGuard;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\Database\BaseConnection;

/** Read-only evidence comparison. No command or grant evidence is accepted here. */
final class RecoveryCheck
{
    public function __construct(
        private BaseConnection $db,
        private OfflineTrust $trust,
        private ChangeSequenceService $changes,
    ) {}

    public static function history(BaseConnection $db, int $device): array
    {
        $row = $db->query('SELECT COUNT(*) AS total,COALESCE(MAX(client_sequence),0) AS last_seq,
            COALESCE(MIN(client_sequence),1) AS first_seq FROM sync_receipts WHERE registered_device_id=?',
            [$device])->getRowArray();
        $floor = (string) $db->query('SELECT COALESCE(MAX(last_pushed_client_sequence),0) AS floor_seq
            FROM device_sync_cursors WHERE registered_device_id=?', [$device])->getRowArray()['floor_seq'];
        $last = (string) $row['last_seq'];
        $behind = strlen($floor) > strlen($last) || (strlen($floor) === strlen($last) && strcmp($floor, $last) > 0);
        // The receipt key is unique across generations for this installation.
        return ['last' => $last, 'continuous' => !$behind && (string) $row['first_seq'] === '1'
            && (string) $row['total'] === (string) $row['last_seq']];
    }

    public function run(ShopContext $c, ?string $proof, array $input): array
    {
        DeviceInput::only($input, ['provision_id','marker','records']);
        $profile = DeviceInput::uuid($input['provision_id'] ?? null);
        $records = $input['records'] ?? [];
        if (!is_string($input['marker'] ?? null) || !is_array($records) || !array_is_list($records) || count($records) > 50) {
            throw new ApiException('VALIDATION_FAILED', 'Check your saved records.', 422);
        }
        if ($this->db->transDepth !== 0 || !$this->db->transBegin()) {
            throw new \RuntimeException('Cannot start the device check.');
        }
        try {
            [, $plan] = (new ControlScopeGuard($this->db))->lockForExchange($c, []);
            if ($records) {
                if (!$plan->permitsMutation()) {
                    throw new ApiException($plan->mode, $plan->message, 403);
                }
                [$device] = $this->trust->downloadScope($c, $proof, $profile, $input['marker']);
            } else {
                $device = $this->trust->exchangeDevice($c, $proof, $profile, $input['marker']);
            }
            $epoch = $this->changes->downloadBoundary();
            $history = self::history($this->db, (int) $device['id']);
            $cursor = $this->db->table('device_sync_cursors')->where(['registered_device_id' => $device['id'],
                'sync_generation_id' => $epoch['id']])->get()->getRowArray();
            if ($cursor && (string) $cursor['last_pushed_client_sequence'] !== $history['last']) {
                $history['continuous'] = false;
            }
            $provision = $this->db->table('offline_user_provisions')->where(['public_id' => $profile,
                'registered_device_id' => $device['id'], 'membership_id' => $c->membershipId])->get()->getRowArray();
            $results = [];
            foreach ($records as $item) {
                if (!$item instanceof \stdClass || !is_string($item->hash ?? null)
                    || !preg_match('/^[a-f0-9]{64}$/D', $item->hash)) {
                    throw new ApiException('VALIDATION_FAILED', 'Check the saved record.', 422);
                }
                DeviceInput::only((array) $item, ['id','hash']);
                $id = DeviceInput::uuid($item->id ?? null);
                $row = $this->db->table('sync_receipts r')->select('r.*')
                    ->join('offline_user_provisions p', 'p.id=r.offline_user_provision_id')
                    ->where(['r.operation_id' => $id, 'r.tenant_id' => $c->tenantId, 'r.shop_id' => $c->shopId,
                        'r.registered_device_id' => $device['id'], 'r.actor_user_id' => $c->userId,
                        'r.actor_membership_id' => $c->membershipId, 'p.public_id' => $profile])->get()->getRowArray();
                $result = ['operation_id' => $id, 'state' => 'REVIEW'];
                if ($row && $row['outcome_detail'] !== null && hash_equals($row['payload_hash'], hex2bin($item->hash))) {
                    $detail = json_decode($row['outcome_detail'], true, 8, JSON_THROW_ON_ERROR);
                    if ($this->verified($c, $row, $detail)) {
                        $result = ['operation_id' => $id, 'state' => $row['state'], 'code' => $row['outcome_code'],
                            'sequence' => (string) $row['client_sequence'], 'resource_id' => $row['resource_public_id']]
                            + array_intersect_key($detail, array_flip(['change_sequence','stock_intake_public_id','stock_movement_public_id','decision']));
                    }
                }
                $results[] = $result;
            }
            $response = $history + ['generation' => $epoch['generation_uuid'], 'device' => $device['public_id'],
                'minimum' => (string) $provision['minimum_valid_version'],
                'app' => [11], 'schema' => [6], 'protocol' => [1], 'commands' => [1], 'results' => $results];
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Cannot complete the device check.');
            }
            return $response;
        } catch (\Throwable $error) {
            if ($this->db->transDepth) $this->db->transRollback();
            throw $error;
        }
    }

    private function verified(ShopContext $c, array $row, array &$detail): bool
    {
        $scope = ['tenant_id' => $c->tenantId, 'shop_id' => $c->shopId];
        if ($row['state'] !== 'ACCEPTED') {
            if (!in_array($row['state'], ['REJECTED','NEEDS_ATTENTION'], true)
                || !$this->db->tableExists('sync_resolutions')) {
                return false;
            }
            $saved = $this->db->table('sync_resolutions')->where($scope + ['operation_id' => $row['operation_id']])
                ->get()->getRowArray();
            if (!$saved) return false;
            $detail['decision'] = $saved['decision'];
            if ($saved['decision'] === 'DISMISS') return $saved['result_id'] === null;
            if (!$saved['result_id']) return false;
            $scope['public_id'] = $saved['result_id'];
            return match ($saved['decision']) {
                'MATCH' => $row['operation_type'] === 'debt.collect'
                    && $this->db->table('debt_payments')->where($scope)->countAllResults() === 1,
                'CORRECT' => $row['operation_type'] === 'sale.complete'
                    && $this->db->table('sales')->where($scope + ['status' => 'POSTED'])->countAllResults() === 1,
                default => false,
            };
        }
        $id = $row['resource_public_id'];
        [$table, $key] = match ($row['operation_type']) {
            'sale.complete' => ['sales', $id],
            'customer.credit_create' => ['customers', $id],
            'debt.collect' => ['debt_payments', $id],
            'intake.receive' => ['stock_intakes', $detail['stock_intake_public_id'] ?? null],
            'stock.remove' => ['stock_movements', $detail['stock_movement_public_id'] ?? null],
            'money.expense','money.withdraw','money.introduce' => ['financial_movements', $id],
            default => [null, null],
        };
        if (!$key || !$id) return false;
        if ($table === 'customers') unset($scope['shop_id']);
        if ($table === 'sales') $scope['status'] = 'POSTED';
        return $this->db->table($table)->where($scope + ['public_id' => $key])->countAllResults() === 1;
    }
}
