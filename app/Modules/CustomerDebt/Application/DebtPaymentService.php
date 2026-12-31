<?php

declare(strict_types=1);

namespace App\Modules\CustomerDebt\Application;

use App\Exceptions\ApiException;
use App\Libraries\Http\RequestContext;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditOccurrence;
use App\Modules\CustomerDebt\Domain\DebtAllocationPlanner;
use App\Modules\CustomerDebt\Infrastructure\{DebtPaymentRepository, DebtSchema};
use App\Modules\Reconciliation\Application\CashControlGuard;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\Sync\Domain\ChangeCommand;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\Database\BaseConnection;

final class DebtPaymentService
{
    private readonly DebtPaymentRepository $repository;

    public function __construct(
        private readonly BaseConnection $database,
        private readonly CommercialAccess $access,
        private readonly AuditService $audit,
        private readonly ChangeSequenceService $changes,
        private readonly RequestContext $request,
    ) {
        $this->repository = new DebtPaymentRepository($database);
    }

    public function preview(ShopContext $context, array $input): array
    {
        $command = DebtPaymentInput::normalize($input);
        return $this->access->mutate($context, $this->permissions($command), function () use ($context, $command): array {
            (new DebtSchema($this->database))->requireReady();
            if ($this->repository->payment($context, $command['public_id'])) {
                $this->assertReplay($context, $command);
                return ['already_saved' => true, 'public_id' => $command['public_id']];
            }
            return $this->review($context, $command);
        });
    }

    public function post(ShopContext $context, array $input): string
    {
        $command = DebtPaymentInput::normalize($input, true);
        return $this->access->mutate($context, $this->permissions($command), function () use ($context, $command, $input): string {
            (new DebtSchema($this->database))->requireReady();
            if ($this->repository->payment($context, $command['public_id'])) {
                $this->assertReplay($context, $command);
                return $command['public_id'];
            }
            $review = $this->review($context, $command);
            if (!hash_equals($review['review_fingerprint'], $input['review_fingerprint'])) {
                throw new ApiException('DEBT_REVIEW_STALE', 'The bills changed after your review. Refresh and review this payment again.', 409);
            }
            $customer = $this->repository->customer($context, $command['customer_public_id']);
            $commands = (new DebtPaymentPostingParticipant($this->database, $this->audit, $this->request))
                ->append($context, $customer, $command, $review);
            // Acquires generation last. No further domain reads/locks/writes after publication.
            $this->changes->publish($commands);
            return $command['public_id'];
        });
    }

    /** Compare the actual allocation under the same locks used by the online preview. */
    public function submit(ShopContext $context, array $facts, int $device): \App\Modules\Sync\Domain\PublishedChange
    {
        if ($this->database->transDepth !== 1) throw new \LogicException('A receipt transaction is required.');
        (new DebtSchema($this->database))->requireReady();
        $input = $facts['payload'];
        $expected = $input['reviewed_bills'];
        unset($input['reviewed_bills']);
        $command = DebtPaymentInput::normalize($input + ['public_id' => $facts['resource_id'], 'occurred_at' => $facts['client_occurred_at']]);
        if ($this->database->table('debt_payments')->where('public_id', $command['public_id'])->countAllResults()) {
            throw new ApiException('DEBT_IDENTITY_CONFLICT', 'Check the original payment.', 409);
        }
        $review = $this->review($context, $command, $expected);
        $customer = $this->repository->customer($context, $command['customer_public_id']);
        $commands = (new DebtPaymentPostingParticipant($this->database, $this->audit, $this->request))
            ->append($context, $customer, $command, $review, device: $device, operation: $facts['operation_id']);
        $published = $this->changes->publish(array_map(fn (ChangeCommand $change) => new ChangeCommand(
            $change->tenantId, $change->shopId, $change->resourceType, $change->resourcePublicId,
            $change->kind, $facts['operation_id']), $commands));
        return end($published);
    }

    public static function verifySplit(array $bills, array $allocations, array $expected): void
    {
        $byId = array_column($bills, null, 'public_id');
        $actual = [];
        foreach ($allocations as $part) {
            $id = $part['receivable_public_id'];
            $bill = $byId[$id];
            $actual[] = ['receivable_public_id' => $id, 'outstanding_amount' => $bill['outstanding_amount'],
                'adjustment_delta' => $bill['adjustment_delta'], 'collected_amount' => $bill['collected_amount'],
                'due_date' => $bill['due_date'], 'applied_amount' => $part['amount']];
        }
        foreach ($actual as $i => $part) {
            ksort($actual[$i]);
            if (isset($expected[$i])) ksort($expected[$i]);
        }
        if ($expected !== $actual) {
            throw new ApiException('DEBT_REVIEW_STALE', 'The bills changed. Check the payment again.', 409);
        }
    }

    private function review(ShopContext $context, array $command, ?array $expected = null): array
    {
        AuditOccurrence::supplied($command['occurred_at']);
        if ($command['channel'] === 'CASH') (new CashControlGuard($this->database))->assertCanAffectCash($context);
        $customer = $this->repository->customer($context, $command['customer_public_id'], true);
        // Inactive identity may still repay a legitimate existing debt.
        $bills = $this->repository->balances($context, (int) $customer['id'], true);
        $plan = (new DebtAllocationPlanner())->plan($bills, $command['amount'], $command['allocation_mode'], $command['allocations']);
        if ($expected !== null) self::verifySplit($bills, $plan['allocations'], $expected);
        $allocations = array_map(static function (array $allocation): array {
            unset($allocation['receivable_id']);
            return $allocation;
        }, $plan['allocations']);
        $state = array_map(static fn(array $bill): array => [
            $bill['public_id'], $bill['adjustment_delta'], $bill['collected_amount'], $bill['outstanding_amount'], $bill['due_date'],
        ], $bills);
        return [
            'already_saved' => false, 'public_id' => $command['public_id'], 'customer_name' => $customer['display_name'],
            'command' => $command, 'allocations' => $allocations,
            'customer_balance_before' => $plan['customer_balance_before'], 'customer_balance_after' => $plan['customer_balance_after'],
            'review_fingerprint' => DebtPaymentInput::fingerprint([$command, $state]),
        ];
    }

    private function assertReplay(ShopContext $context, array $command): void
    {
        $payment = $this->repository->payment($context, $command['public_id']);
        if ($payment['reversal_of_debt_payment_id'] !== null) throw new ApiException('DEBT_IDENTITY_CONFLICT', 'This reference belongs to a different payment action.', 409);
        $recorded = $this->repository->recordedEvidence($context, $command['public_id']);
        if ($expected !== null) self::verifySplit($bills, $plan['allocations'], $expected);
        $allocations = array_map(static fn(array $a): array => [
            'receivable_public_id' => $a['receivable_public_id'], 'amount' => (string) $a['amount'], 'allocation_order' => (int) $a['allocation_order'],
        ], $this->repository->allocations($context, (int) $payment['id']));
        foreach (['customer_public_id', 'channel', 'amount', 'external_reference', 'occurred_at'] as $key) {
            if ($payment[$key] !== $command[$key]) throw new ApiException('DEBT_IDENTITY_CONFLICT', 'This payment reference was already saved with different details.', 409);
        }
        if (!hash_equals((string) ($recorded['metadata']['allocation_fingerprint'] ?? ''), DebtPaymentInput::fingerprint($allocations))) {
            throw new ApiException('DEBT_EVIDENCE_INVALID', 'This payment needs checking. Ask the shop owner for help.', 409);
        }
        if (!hash_equals((string) $recorded['metadata']['command_fingerprint'], DebtPaymentInput::fingerprint($command))) {
            throw new ApiException('DEBT_IDENTITY_CONFLICT', 'This payment reference was already used for different details. Check the saved payment.', 409);
        }
    }

    private function permissions(array $command): array
    {
        $permissions = ['customer.view', 'debt.view', 'debt.payment.record'];
        if ($command['allocation_mode'] === 'EXPLICIT') $permissions[] = 'debt.payment.allocate';
        return $permissions;
    }
}
