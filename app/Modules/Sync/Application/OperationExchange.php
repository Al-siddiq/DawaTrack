<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\{AuditActor, AuditAppendCommand, AuditCategory, AuditOccurrence};
use App\Modules\Device\Infrastructure\DeviceQuery;
use App\Modules\FinancialMovement\Application\MovementRecordingService;
use App\Modules\Reconciliation\Application\ControlScopeGuard;
use App\Modules\Sync\Domain\OperationEnvelope;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\{BaseConnection, RawSql};

final class OperationExchange
{
    public function __construct(
        private BaseConnection $db,
        private AuditService $audit,
        private ChangeSequenceService $changes,
        private MovementRecordingService $movements,
        private TradingOperations $trading,
    ) {}

    public function run(ShopContext $context, ?string $cookie, OperationEnvelope $message, bool $lookup): array
    {
        if ($this->db->transDepth !== 0) {
            throw new \LogicException('The exchange must own its transaction.');
        }
        $this->db->transException(true);
        for ($attempt = 0; ; $attempt++) {
            if (!$this->db->transBegin()) {
                throw new \RuntimeException('Could not start exchange.');
            }
            try {
                $result = $this->locked($context, $cookie, $message, $lookup);
                if (!$this->db->transStatus() || !$this->db->transCommit()) {
                    throw new \RuntimeException('Unknown exchange result.');
                }
            } catch (\Throwable $e) {
                if ($this->db->transDepth && !$this->db->transRollback()) {
                    throw new \RuntimeException('Could not confirm rollback.', 0, $e);
                }
                // A concurrent unique winner is visible only in a fresh transaction.
                if (!$attempt && (int) $e->getCode() === 1062) {
                    $this->db->resetTransStatus();
                    continue;
                }
                throw $e;
            }
            // Commit collision evidence even though the HTTP response denies the request.
            if ($result instanceof ApiException) {
                throw $result;
            }
            return $result;
        }
    }

    private function locked(ShopContext $c, ?string $cookie, OperationEnvelope $msg, bool $lookup): array|ApiException
    {
        $cmd = $msg->command;
        [$member, $plan] = (new ControlScopeGuard($this->db))->lockForExchange($c, $msg->permissions());
        $device = (new DeviceQuery($this->db))->authenticated($c, $cookie, true);
        if (!$device || $device['status'] !== 'ACTIVE' || $device['public_id'] !== $cmd['device_id']) {
            throw new ApiException('DEVICE_PROOF_REQUIRED', 'Check this device online.', 409);
        }
        $id = (int) $device['id'];
        [$provision, $claims] = $this->grant($c, $id, $msg);
        if (in_array($cmd['type'], ['money.withdraw', 'money.introduce'], true)
            && ($member['role'] !== 'PRIMARY_OWNER' || ($claims['rights']['owner'] ?? false) !== true)) {
            throw new ApiException('PERMISSION_DENIED', 'Only the shop owner can add or take out money.', 403);
        }
        $epoch = $this->changes->downloadBoundary();
        $this->generation($cmd, $epoch['generation_uuid']);
        $progress = $this->db->query('SELECT * FROM device_sync_cursors WHERE registered_device_id=? AND sync_generation_id=? FOR UPDATE',
            [$id, $epoch['id']])->getRowArray();
        if (!$progress) {
            throw new ApiException('DOWNLOAD_REQUIRED', 'Download your shop records first.', 409);
        }
        $actor = AuditActor::tenantDevice($c->userId, $c->membershipId, $c->tenantId, $c->shopId, $id);
        $scope = ['tenant_id' => $c->tenantId, 'shop_id' => $c->shopId, 'actor_user_id' => $c->userId,
            'actor_membership_id' => $c->membershipId, 'registered_device_id' => $id,
            'offline_user_provision_id' => $provision['id'], 'sync_generation_id' => $epoch['id']];
        $op = $cmd['operation_id'];
        $seq = $cmd['client_sequence'];
        $prior = $this->db->query('SELECT * FROM sync_receipts WHERE operation_id=? OR (registered_device_id=? AND client_sequence=?)',
            [$op, $id, $seq])->getResultArray();
        if ($prior) {
            $row = $prior[0];
            $detail = json_decode($row['outcome_detail'], true, 8, JSON_THROW_ON_ERROR);
            $sameLink = !$msg->linked || $row['state'] !== 'ACCEPTED'
                || ($detail['linked_hash'] ?? '') === bin2hex($msg->linked->hash);
            if ($sameLink && count($prior) === 1 && !array_diff_assoc($scope, $row) && $row['operation_id'] === $op
                && (string) $row['client_sequence'] === $seq && hash_equals($row['payload_hash'], $msg->hash)) {
                return $this->result($row);
            }
            $this->event($actor, $cmd, 'sync.identity_conflict', 'Saved operation identity did not match.');
            return new ApiException('IDENTITY_CONFLICT', 'Check the original saved record.', 409);
        }
        if ($lookup) {
            return ['operation_id' => $op, 'state' => 'UNKNOWN'];
        }

        // Check the complete prefix. Never repair a missing receipt from a cursor alone.
        $prefix = $this->db->query('SELECT COUNT(*) AS total,COALESCE(MAX(client_sequence),0) AS last_seq
            FROM sync_receipts WHERE registered_device_id=?', [$id])->getRowArray();
        if ((string) $prefix['total'] !== (string) $prefix['last_seq']
            || (string) $prefix['last_seq'] !== (string) $progress['last_pushed_client_sequence']
            || (string) ((int) $prefix['total'] + 1) !== $seq) {
            throw new ApiException('SEQUENCE_GAP', 'An earlier record needs to be checked on this device.', 409);
        }
        $parents = $detail = [];
        $reason = null;
        foreach ($cmd['depends_on'] as $dep) {
            $parent = $this->db->table('sync_receipts')->where($scope + ['operation_id' => $dep])->get()->getRowArray();
            if (!$parent || (int) $parent['client_sequence'] >= (int) $seq) {
                throw new ApiException('DEPENDENCY_MISSING', 'Check the earlier record first.', 409);
            }
            $parents[$dep] = $parent;
            if ($parent['state'] !== 'ACCEPTED') {
                $reason = 'DEPENDENCY_FAILED';
            }
        }
        if ($cmd['type'] === 'sale.complete' && !$parents && (int) $seq > 1) {
            $previous = $this->db->table('sync_receipts')->where($scope + [
                'client_sequence' => (int) $seq - 1, 'operation_type' => 'customer.credit_create',
            ])->get()->getRowArray();
            if ($previous && (json_decode($previous['outcome_detail'], true)['linked_operation_id'] ?? null) === $op) {
                $reason = 'LINKED_SALE_CHANGED';
            }
        }
        $now = UtcTimestamp::now();
        $occurred = $cmd['client_occurred_at'];
        // A client timestamp cannot establish that an unobserved command preceded expiry.
        if (!$plan->permitsMutation() || $now >= $claims['offline_authorized_until']
            || $occurred < $claims['validated_at'] || $occurred > $now) {
            $reason ??= 'TIMING_REVIEW';
        }
        $candidate = $scope + ['operation_id' => $op, 'operation_type' => $cmd['type'],
            'client_sequence' => $seq, 'client_occurred_at' => $occurred,
            'device_local_offset_minutes' => $cmd['device_local_offset_minutes'],
            'payload_hash' => new RawSql("X'" . bin2hex($msg->hash) . "'"),
            'provision_version' => $cmd['provision_version'], 'offline_authorized_until' => $claims['offline_authorized_until'],
            'state' => 'NEEDS_ATTENTION', 'outcome_code' => 'TIMING_REVIEW',
            'completed_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        $this->db->table('sync_receipts')->insert($candidate);
        $this->db->query('SAVEPOINT operation_effect');
        $state = 'NEEDS_ATTENTION';
        if (!$reason) {
            if (str_starts_with($cmd['type'], 'money.')) {
                $change = $this->movements->submitMovement($c, $cmd, $id);
            } else {
                try {
                    [$change, $detail] = $this->trading->submit($c, $msg, $id, $parents, $claims['rights']['permissions']);
                } catch (ApiException $e) {
                    // Infrastructure, Audit and publication failures remain retryable.
                    if (!in_array($e->errorCode, [
                        'VALIDATION_FAILED', 'RESOURCE_NOT_FOUND', 'CUSTOMER_REQUIRED', 'PAYMENT_EXCEEDS_TOTAL', 'CUSTOMER_NOT_FOUND',
                        'CUSTOMER_INACTIVE', 'CUSTOMER_ID_CONFLICT', 'PRODUCT_NOT_FOUND', 'PRODUCT_INACTIVE',
                        'PRODUCT_UNIT_CHANGED', 'SALE_PRICE_PERMISSION_REQUIRED', 'SALE_IDENTITY_CONFLICT',
                        'LINKED_SALE_CHANGED', 'DEBT_AMOUNT_EXCEEDS_BALANCE', 'DEBT_REVIEW_STALE',
                        'DEBT_ALLOCATION_LIMIT', 'DEBT_IDENTITY_CONFLICT', 'INVENTORY_STATE_CONFLICT',
                        'PRODUCT_CHANGED', 'INVALID_MOVEMENT_QUANTITY', 'STOCK_QUANTITY_OVERFLOW', 'OPENING_CASH_REQUIRED', 'CASH_CONTROL_ACTIVE', 'STOCK_CONTROL_ACTIVE',
                    ], true)) throw $e;
                    $change = $e->errorCode;
                }
            }
            if (is_string($change)) {
                $reason = $change;
                $state = $reason === 'VALIDATION_FAILED' ? 'REJECTED' : 'NEEDS_ATTENTION';
            } else {
                $this->generation($cmd, $change->generationUuid);
                $state = 'ACCEPTED';
            }
        }
        if ($reason) {
            $this->db->query('ROLLBACK TO SAVEPOINT operation_effect');
            // An excluded installation can return before the count finishes. Keep an earlier
            // command retryable without consuming its sequence or changing the open snapshot.
            if (in_array($reason,['CASH_CONTROL_ACTIVE','STOCK_CONTROL_ACTIVE'],true)
                && $this->db->tableExists('reconciliation_device_acknowledgements')) {
                $scope = $reason === 'CASH_CONTROL_ACTIVE' ? 'CASH' : 'STOCK';
                $held = $this->db->query("SELECT s.id FROM reconciliation_sessions s
                    JOIN reconciliation_device_acknowledgements a ON a.reconciliation_session_id=s.id
                    AND a.tenant_id=s.tenant_id AND a.shop_id=s.shop_id
                    WHERE s.tenant_id=? AND s.shop_id=? AND s.scope IN (?, 'FULL') AND s.cutoff_at>=?
                    AND s.status IN ('COUNTING','COUNTS_COMMITTED','REVIEW')
                    AND a.registered_device_id=? AND a.readiness_status='EXCLUDED' LIMIT 1",
                    [$c->tenantId,$c->shopId,$scope,$occurred,$id])->getRowArray();
                if ($held) {
                    throw new ApiException('COUNT_IN_PROGRESS','Keep this record. Send it again when the check ends.',503);
                }
            }
            ExceptionReview::retain($this->db, $msg, $reason);
            $this->event($actor, $cmd, 'sync.declined', $reason);
            $this->generation($cmd, $this->changes->acquireWatermark()->generationUuid);
        }
        $end = UtcTimestamp::now();
        $fields = ['state' => $state, 'outcome_code' => $reason ?? 'POSTED', 'completed_at' => $end, 'updated_at' => $end,
            'outcome_detail' => json_encode($reason ? [] : ['change_sequence' => (string) $change->sequence] + $detail, JSON_THROW_ON_ERROR),
            'resource_public_id' => $reason ? null : $cmd['resource_id'], 'resource_type' => $reason ? null : match ($cmd['type']) {
                'customer.credit_create' => 'customer', 'sale.complete' => 'sale', 'debt.collect' => 'debt_payment',
                'intake.receive' => 'stock_intake', 'stock.remove' => 'stock_movement',
                'money.expense', 'money.withdraw', 'money.introduce' => 'financial_movement',
            },
            'server_accepted_at' => $reason ? null : $end];
        $this->db->table('sync_receipts')->where('operation_id', $op)->update($fields);
        $this->db->table('device_sync_cursors')->where('id', $progress['id'])->update([
            'last_pushed_client_sequence' => $seq, 'updated_at' => $end,
        ]);
        return $this->result($fields + $candidate);
    }

    private function grant(ShopContext $c, int $id, OperationEnvelope $msg): array
    {
        $cmd = $msg->command;
        $row = $this->db->query("SELECT * FROM offline_user_provisions WHERE registered_device_id=? AND membership_id=?
            AND tenant_id=? AND shop_id=? AND user_id=? AND status='ACTIVE' FOR UPDATE",
            [$id, $c->membershipId, $c->tenantId, $c->shopId, $c->userId])->getRowArray();
        try {
            $claims = json_decode(service('encrypter')->decrypt(base64_decode($msg->evidence, true)), true, 12, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            $claims = null;
        }
        $expected = ['purpose' => 'offline-v1', 'public_id' => $cmd['provision_id'], 'device' => $cmd['device_id'],
            'tenant_id' => $c->tenantId, 'shop_id' => $c->shopId, 'membership_id' => $c->membershipId, 'user_id' => $c->userId,
            'registered_device_id' => $id, 'provision_version' => $cmd['provision_version'], 'status' => 'ACTIVE'];
        if (!$row || !isset($row['minimum_valid_version']) || $row['public_id'] !== $cmd['provision_id']
            || ($claims['purpose'] ?? null) !== 'offline-v1' || array_diff_assoc($expected, $claims)
            || array_diff($msg->permissions(), $claims['rights']['permissions'])
            || $claims['provision_version'] < $row['minimum_valid_version'] || $claims['provision_version'] > $row['provision_version']
            || !$this->db->table('users')->where(['id' => $c->userId, 'active' => 1, 'deleted_at' => null])->countAllResults()) {
            throw new ApiException('PROVISION_CHANGED', 'Sign in with the original account to check this record.', 409);
        }
        return [$row, $claims];
    }

    private function generation(array $cmd, string $generation): void
    {
        if ($generation !== $cmd['generation']) {
            throw new ApiException('GENERATION_CHANGED', 'Check your saved work online.', 409);
        }
    }

    private function event(AuditActor $actor, array $cmd, string $action, string $reason): void
    {
        $this->audit->append(new AuditAppendCommand($actor, $action, AuditCategory::SYNC, 'registered_device',
            $cmd['device_id'], $reason, occurrence: AuditOccurrence::supplied(UtcTimestamp::now(), $cmd['operation_id'])));
    }

    private function result(array $row): array
    {
        $mapping = json_decode($row['outcome_detail'], true, 8, JSON_THROW_ON_ERROR);
        unset($mapping['linked_hash'], $mapping['linked_operation_id']);
        return ['operation_id' => $row['operation_id'], 'state' => $row['state'], 'code' => $row['outcome_code'],
            'resource_id' => $row['resource_public_id']] + $mapping;
    }
}
