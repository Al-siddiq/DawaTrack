<?php

declare(strict_types=1);

namespace App\Modules\Sync\Application;

use App\Exceptions\ApiException;
use App\Libraries\Http\RequestContext;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\{AuditActor, AuditAppendCommand, AuditCategory, AuditOccurrence};
use App\Modules\Device\Application\{DeviceInput, OfflineTrust};
use App\Modules\Reconciliation\Application\BlindReadPolicy;
use App\Modules\Sales\Application\{CommercialAccess, CommercialDecimal, SaleMoney, SalePostingService};
use App\Modules\Sync\Domain\OperationEnvelope;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\{SensitiveReason, UtcTimestamp, Uuid};
use CodeIgniter\Database\BaseConnection;

final class ExceptionReview
{
    public function __construct(
        private BaseConnection $db,
        private CommercialAccess $access,
        private AuditService $audit,
        private ChangeSequenceService $changes,
        private RequestContext $request,
    ) {}

    /** Called only after a verified refusal. Never retain transport credentials. */
    public static function retain(BaseConnection $db, OperationEnvelope $message, string $code): void
    {
        $cmd = $message->command;
        if (!(($cmd['type'] === 'sale.complete' && $code === 'SALE_PRICE_PERMISSION_REQUIRED')
            || $cmd['type'] === 'debt.collect') || !$db->tableExists('sync_review_evidence')) return;
        $id = $cmd['operation_id'];
        if ($db->table('sync_review_evidence')->where('operation_id', $id)->countAllResults()) return;
        $db->table('sync_review_evidence')->insert(['operation_id' => $id,
            'sealed_command' => base64_encode(service('encrypter')->encrypt(self::canonical($cmd)))]);
    }

    private static function canonical(array $cmd): string
    {
        return json_encode($cmd, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    private function evidence(array $row): ?array
    {
        if (empty($row['sealed_command'])) return null;
        $bytes = service('encrypter')->decrypt(base64_decode($row['sealed_command'], true));
        if (!hash_equals($row['payload_hash'], hash('sha256', $bytes, true))) $this->conflict();
        return json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    }

    private function conflict(): never
    {
        throw new ApiException('REVIEW_CHANGED', 'Check the original record and reload the review.', 409);
    }

    /** The count is a last-known device report. It never moves an acknowledgement or a sequence. */
    public function report(ShopContext $c, ?string $cookie, array $input): array
    {
        DeviceInput::only($input, ['provision_id','marker','generation','pending','ids']);
        $profile = DeviceInput::uuid($input['provision_id'] ?? null);
        $generation = DeviceInput::uuid($input['generation'] ?? null);
        $pending = $input['pending'] ?? null;
        $ids = $input['ids'] ?? null;
        if (!is_int($pending) || $pending < 0 || $pending > 4294967295 || !is_string($input['marker'] ?? null)
            || !is_array($ids) || !array_is_list($ids) || count($ids) > 100) $this->conflict();
        foreach ($ids as $id) DeviceInput::uuid($id);
        return $this->access->mutate($c, [], function () use ($c,$cookie,$profile,$generation,$pending,$ids,$input) {
            [$device] = (new OfflineTrust($this->db,$this->access,$this->audit))->downloadScope($c,$cookie,$profile,$input['marker']);
            $epoch = $this->changes->downloadBoundary();
            if ($epoch['generation_uuid'] !== $generation) $this->conflict();
            $where = ['tenant_id'=>$c->tenantId, 'shop_id'=>$c->shopId, 'registered_device_id'=>$device['id'],
                'sync_generation_id'=>$epoch['id']];
            if (!$this->db->table('device_sync_cursors')->where($where)->countAllResults()) $this->conflict();
            $this->db->table('device_sync_cursors')->where($where)->update(['reported_pending'=>$pending,'reported_at'=>UtcTimestamp::now()]);
            if (!$ids) return ['resolved'=>[]];
            $rows = $this->db->table('sync_receipts r')->select('r.operation_id,s.decision')
                ->join('sync_resolutions s','s.operation_id=r.operation_id AND s.tenant_id=r.tenant_id AND s.shop_id=r.shop_id')
                ->where(['r.tenant_id'=>$c->tenantId,'r.shop_id'=>$c->shopId,'r.registered_device_id'=>$device['id'],
                    'r.sync_generation_id'=>$epoch['id'],'r.actor_membership_id'=>$c->membershipId,'r.actor_user_id'=>$c->userId])
                ->whereIn('r.operation_id',$ids)->get()->getResultArray();
            return ['resolved'=>$rows];
        });
    }

    private function owner(ShopContext $c): void
    {
        $c->requireOwner();
        if (!$this->db->table('tenant_memberships')->where(['id'=>$c->membershipId, 'tenant_id'=>$c->tenantId,
            'user_id'=>$c->userId, 'status'=>'ACTIVE', 'role'=>'PRIMARY_OWNER'])->countAllResults()) {
            throw new ApiException('PERMISSION_DENIED', 'Only the shop owner can decide this.', 403);
        }
        (new BlindReadPolicy($this->db))->assertSourceVisible($c, '/api/v1/shop/audit-events');
    }

    private function card(ShopContext $c, array $row, ?array $command): array
    {
        $card = ['id'=>$row['operation_id'], 'type'=>$row['operation_type'], 'code'=>$row['outcome_code'],
            'state'=>$row['state'], 'time'=>$row['client_occurred_at'], 'device'=>$row['display_name']];
        if (!$command) return $card;
        $p = $command['payload'];
        if (isset($p['customer_public_id'])) {
            $customer = $this->db->table('customers')->select('display_name')
                ->where(['tenant_id'=>$c->tenantId, 'public_id'=>$p['customer_public_id']])->get()->getRowArray();
            $card['customer'] = ($customer['display_name'] ?? 'Unavailable customer') . ' · ' . $p['customer_public_id'];
        }
        if ($command['type'] === 'sale.complete') {
            $card['due'] = $p['due_date'] ?? null;
            $card['cash'] = $p['cash_amount'];
            $card['transfer'] = $p['transfer_amount'];
            $card['lines'] = [];
            $products = $this->db->table('products')->select('public_id,name,current_selling_price,unit_name,status')
                ->where('tenant_id', $c->tenantId)->whereIn('public_id', array_column($p['items'], 'product_public_id'))
                ->get()->getResultArray();
            $byId = array_column($products, null, 'public_id');
            $canPost = true;
            foreach ($p['items'] as $line) {
                $product = $byId[$line['product_public_id']] ?? null;
                if (!$product || $product['status'] !== 'ACTIVE' || $product['unit_name'] !== $line['observed_unit']) $canPost = false;
                $card['lines'][] = ['name'=>$product['name'] ?? 'Unavailable product', 'unit'=>$line['observed_unit'],
                    'quantity'=>$line['quantity'], 'price'=>$line['unit_selling_price'], 'current'=>$product['current_selling_price'] ?? null];
            }
            try {
                $decimal = new CommercialDecimal($this->db);
                $total = SaleMoney::sum(array_map(fn ($line) => $decimal->lineAmount(
                    $line['quantity'], $line['unit_selling_price']), $p['items']));
                $card['credit'] = SaleMoney::composition($total, $card['cash'], $card['transfer'])['credit_amount'];
            } catch (ApiException) {
                $canPost = false;
            }
            if ($canPost && $row['outcome_code'] === 'SALE_PRICE_PERMISSION_REQUIRED') {
                $card['review'] = hash('sha256', self::canonical($card));
            }
        } elseif ($command['type'] === 'debt.collect') {
            $card['payment'] = ['amount'=>$p['amount'], 'channel'=>$p['channel'],
                'bills'=>array_map(static fn ($bill) => ($bill['receivable_public_id'] ?? $bill['sale_operation_id']) . ' · ₦' . $bill['applied_amount'], $p['reviewed_bills'])];
        }
        return $card;
    }

    private const SOURCE = "SELECT r.*,d.display_name,e.sealed_command FROM sync_receipts r
        JOIN registered_devices d ON d.id=r.registered_device_id AND d.tenant_id=r.tenant_id AND d.shop_id=r.shop_id
        LEFT JOIN sync_review_evidence e ON e.operation_id=r.operation_id
        WHERE r.tenant_id=? AND r.shop_id=? AND r.sync_generation_id=? AND r.state IN ('REJECTED','NEEDS_ATTENTION')";

    public function queue(ShopContext $c, int $page): array
    {
        $this->owner($c);
        $this->access->read($c, 'sale.view');
        $generation = $this->db->table('sync_generations')->where('status','ACTIVE')->get()->getRowArray();
        if (!$generation || $page < 1 || $page > 100000) $this->conflict();
        $offset = ($page - 1) * 10;
        $rows = $this->db->query(self::SOURCE . " AND NOT EXISTS
            (SELECT 1 FROM sync_resolutions s WHERE s.operation_id=r.operation_id)
            ORDER BY r.completed_at,r.operation_id LIMIT 11 OFFSET $offset",
            [$c->tenantId, $c->shopId, $generation['id']])->getResultArray();
        return ['more'=>count($rows)>10, 'items'=>array_map(fn ($row) => $this->card($c, $row, $this->evidence($row)),
            array_slice($rows, 0, 10))];
    }

    public function decide(ShopContext $c, array $input): array
    {
        $c->requireOwner();
        DeviceInput::only($input, ['id','decision','reason','target','review']);
        $id = DeviceInput::uuid($input['id'] ?? null);
        $decision = $input['decision'] ?? null;
        if (!in_array($decision, ['DISMISS','MATCH','CORRECT'], true) || !is_string($input['reason'] ?? null)) $this->conflict();
        $reason = SensitiveReason::require($input['reason']);
        $target = $decision === 'MATCH' ? DeviceInput::uuid($input['target'] ?? null) : null;
        $rights = $decision === 'CORRECT' ? ['sale.view','sale.record','sale.price_override'] : [];
        return $this->access->mutate($c, $rights, function () use ($c,$id,$reason,$target,$decision,$input) {
            $this->owner($c);
            $epoch = $this->changes->downloadBoundary();
            $row = $this->db->query(self::SOURCE . ' AND r.operation_id=? FOR UPDATE',
                [$c->tenantId,$c->shopId,$epoch['id'],$id])->getRowArray();
            if (!$row) $this->conflict();
            $prior = $this->db->table('sync_resolutions')->where('operation_id',$id)->get()->getRowArray();
            if ($prior) {
                if ($prior['decision'] !== $decision || $prior['reason'] !== $reason ||
                    ($decision === 'MATCH' && $prior['result_id'] !== $target)) $this->conflict();
                return ['decision_id'=>$prior['decision_id'], 'result_id'=>$prior['result_id']];
            }
            $cmd = $this->evidence($row);
            $key = Uuid::v4();
            if ($decision === 'MATCH') {
                if (!$cmd || $cmd['type'] !== 'debt.collect') $this->conflict();
                $this->matchPayment($c, $row, $cmd['payload'], $target);
            }
            if ($decision === 'CORRECT') {
                $card = $this->card($c, $row, $cmd);
                if (!isset($card['review']) || $card['review'] !== ($input['review'] ?? null)) $this->conflict();
                // Keep sale and line IDs to reject any independent posting of this identity.
                $target = $cmd['resource_id'];
                $cmd['operation_id'] = $key;
            }
            $now = UtcTimestamp::now();
            $this->db->table('sync_resolutions')->insert(['operation_id'=>$id, 'decision_id'=>$key,
                'tenant_id'=>$c->tenantId, 'shop_id'=>$c->shopId, 'reviewer_membership_id'=>$c->membershipId,
                'reviewer_user_id'=>$c->userId, 'decision'=>$decision, 'reason'=>$reason, 'result_id'=>$target, 'decided_at'=>$now]);
            $this->audit->append(new AuditAppendCommand(AuditActor::tenantUser($c->userId,$c->membershipId,$c->tenantId,$c->shopId),
                'sync.resolved', AuditCategory::SYNC, 'sync_resolution', $key, $reason,
                ['decision'=>$decision, 'result_id'=>$target, 'original_operation'=>$id], occurrence: AuditOccurrence::supplied($now,$id)));
            if ($decision === 'CORRECT') {
                $sales = new SalePostingService($this->db,$this->access,$this->audit,$this->changes,$this->request);
                [$published] = $sales->submit($c, $cmd, null, true);
                if ($published->generationUuid !== $epoch['generation_uuid']) $this->conflict();
            } elseif ($this->changes->acquireWatermark()->generationUuid !== $epoch['generation_uuid']) $this->conflict();
            return ['decision_id'=>$key, 'result_id'=>$target];
        });
    }

    private function matchPayment(ShopContext $c, array $row, array $p, string $target): void
    {
        $scope = [$c->tenantId, $c->shopId];
        $payment = $this->db->query('SELECT p.id,p.amount,p.channel,p.external_reference,c.public_id FROM debt_payments p
            JOIN customers c ON c.tenant_id=p.tenant_id AND c.id=p.customer_id
            WHERE p.tenant_id=? AND p.shop_id=? AND p.public_id=? AND p.reversal_of_debt_payment_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM debt_payments x WHERE x.tenant_id=p.tenant_id AND x.shop_id=p.shop_id
                AND x.reversal_of_debt_payment_id=p.id) FOR UPDATE', [...$scope,$target])->getRowArray();
        if (!$payment || $payment['public_id'] !== $p['customer_public_id'] || $payment['amount'] !== $p['amount']
            || $payment['channel'] !== $p['channel']
            || (isset($p['external_reference']) && $payment['external_reference'] !== trim($p['external_reference']))) $this->conflict();
        $actual = $this->db->query('SELECT r.public_id,a.amount FROM debt_payment_allocations a
            JOIN receivables r ON r.id=a.receivable_id AND r.tenant_id=a.tenant_id AND r.shop_id=a.shop_id
            WHERE a.tenant_id=? AND a.shop_id=? AND a.debt_payment_id=? FOR UPDATE', [...$scope,$payment['id']])->getResultArray();
        $expected = [];
        foreach ($p['reviewed_bills'] as $bill) {
            $ref = $bill['receivable_public_id'] ?? null;
            if (!$ref) {
                $parent = $this->db->table('sync_receipts')->where(['operation_id'=>$bill['sale_operation_id'],
                    'tenant_id'=>$c->tenantId,'shop_id'=>$c->shopId,'registered_device_id'=>$row['registered_device_id'],
                    'actor_membership_id'=>$row['actor_membership_id'],'sync_generation_id'=>$row['sync_generation_id'],
                    'state'=>'ACCEPTED','operation_type'=>'sale.complete'])->get()->getRowArray();
                $ref = json_decode($parent['outcome_detail'] ?? '{}',true)['receivable_public_id'] ?? null;
            }
            if (!$ref || isset($expected[$ref])) $this->conflict();
            $expected[$ref] = $bill['applied_amount'];
        }
        if (count($actual) !== count($expected)) $this->conflict();
        foreach ($actual as $item) {
            if (($expected[$item['public_id']] ?? null) !== $item['amount']) $this->conflict();
            unset($expected[$item['public_id']]);
        }
    }
}
