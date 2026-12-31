<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Libraries\Http\RequestContext;
use App\Modules\Audit\Application\AuditService;
use App\Modules\CustomerDebt\Application\{CustomerService, DebtPaymentService};
use App\Modules\Inventory\Application\{IntakePostingService, ManualMovementService};
use App\Modules\Sales\Application\{CommercialAccess, CommercialDecimal, SaleMoney, SalePostingService};
use App\Modules\Sync\Domain\OperationEnvelope;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\Database\BaseConnection;

final class TradingOperations
{
    public function __construct(
        private BaseConnection $db,
        private CommercialAccess $access,
        private AuditService $audit,
        private ChangeSequenceService $changes,
        private RequestContext $request,
    ) {}

    public function submit(ShopContext $c, OperationEnvelope $message, int $device, array $parents, array $original): array
    {
        $cmd = $message->command;
        $p = $cmd['payload'];
        if (in_array($cmd['type'], ['intake.receive','stock.remove'], true)) {
            $inventory = $cmd['type'] === 'intake.receive'
                ? new IntakePostingService($this->db, $this->audit, $this->changes, $this->request)
                : new ManualMovementService($this->db, $this->audit, $this->changes, $this->request);
            return $inventory->submit($c, $cmd, $device);
        }
        if ($cmd['type'] === 'debt.collect') {
            foreach (['allocations', 'reviewed_bills'] as $key) {
                foreach ($p[$key] as $i => $bill) {
                    if (!isset($bill['sale_operation_id'])) continue;
                    $parent = $parents[$bill['sale_operation_id']] ?? null;
                    $result = $parent ? json_decode($parent['outcome_detail'], true, 8, JSON_THROW_ON_ERROR) : [];
                    if (!$parent || $parent['operation_type'] !== 'sale.complete' || empty($result['receivable_public_id'])) {
                        throw new ApiException('DEBT_REVIEW_STALE', 'Check the original bill.', 409);
                    }
                    unset($p[$key][$i]['sale_operation_id']);
                    $p[$key][$i]['receivable_public_id'] = $result['receivable_public_id'];
                }
            }
            $cmd['payload'] = $p;
            $payments = new DebtPaymentService($this->db, $this->access, $this->audit, $this->changes, $this->request);
            return [$payments->submit($c, $cmd, $device), []];
        }
        $sale = $message->linked?->command ?? $cmd;
        foreach ($sale['payload']['items'] as $line) {
            if ($line['unit_selling_price'] !== $line['observed_price'] &&
                (!in_array('sale.price_override', $original, true) || !$this->access->allows($c, 'sale.price_override'))) {
                throw new ApiException('SALE_PRICE_PERMISSION_REQUIRED', 'Check the selling price.', 409);
            }
        }
        if ($message->linked) {
            $decimal = new CommercialDecimal($this->db);
            $basket = $sale['payload'];
            $total = SaleMoney::sum(array_map(fn ($item) => $decimal->lineAmount($item['quantity'],
                $item['unit_selling_price']), $basket['items']));
            $amounts = SaleMoney::composition($total, $basket['cash_amount'], $basket['transfer_amount']);
            if ($amounts['credit_amount'] === '0.00') {
                throw new ApiException('VALIDATION_FAILED', 'Only add a customer for an unpaid sale.', 422);
            }
            $customers = new CustomerService($this->db, $this->access, $this->audit, $this->changes);
            return [$customers->submit($c, $cmd, $device), ['linked_hash' => bin2hex($message->linked->hash),
                'linked_operation_id' => $sale['operation_id']]];
        }
        foreach ($parents as $parent) {
            $detail = json_decode($parent['outcome_detail'], true, 8, JSON_THROW_ON_ERROR);
            if ($parent['operation_type'] !== 'customer.credit_create' || $parent['resource_public_id'] !== ($p['customer_public_id'] ?? null)
                || ($detail['linked_hash'] ?? '') !== bin2hex($message->hash)) {
                throw new ApiException('LINKED_SALE_CHANGED', 'Review the original credit sale.', 409);
            }
        }
        $posting = new SalePostingService($this->db, $this->access, $this->audit, $this->changes, $this->request);
        return $posting->submit($c, $cmd, $device, in_array('sale.price_override', $original, true));
    }
}
