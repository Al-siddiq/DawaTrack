<?php
declare(strict_types=1);

use App\Modules\Audit\Application\AuditService;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sales\Infrastructure\SalesReportQuery;
use App\Modules\TenantShop\Infrastructure\ShopContext;

if (!isset($db, $options) || PHP_SAPI !== 'cli') exit(2);
foreach ([
    'sales' => ['COUNT(*)','100'],
    'sale_items' => ['SUM(line_sales_amount)','100000.00'],
    'sale_payments' => ['COUNT(*)','0'],
    'receivables' => ['SUM(original_amount)','100000.00'],
    'debt_payments' => ['COUNT(*)','0'],
    'financial_movements' => ['COUNT(*)','0'],
    'stock_positions' => ['SUM(expected_quantity)','9900.0000'],
    'stock_movements' => ['SUM(quantity_delta)','-100.0000'],
    'sync_receipts' => ["COUNT(DISTINCT CASE WHEN state='ACCEPTED' THEN operation_id END)",'100'],
    'audit_events' => ["COUNT(DISTINCT CASE WHEN action_code='sale.posted' THEN sync_operation_id END)",'100'],
    'sync_changes' => ['COUNT(*)','400'],
    'reconciliation_sessions' => ['COUNT(*)','0'],
] as $table=>[$aggregate,$expected]) {
    $value = $db->query("SELECT $aggregate AS measured FROM $table WHERE tenant_id=1 AND shop_id=1")->getRowArray();
    verify((string)$value['measured'] === $expected, $table);
    if ($table !== 'stock_positions') {
        verify(!$db->table($table)->where(['tenant_id'=>2,'shop_id'=>2])->countAllResults(), 'Foreign effect in '.$table);
    }
}
verify($db->table('stock_positions')->where('tenant_id',2)->get()->getRowArray()['expected_quantity']==='10.0000','South');
verify($db->table('device_sync_cursors')->where(['tenant_id'=>1,'shop_id'=>1,'last_acknowledged_sequence'=>500,
    'last_delivered_sequence'=>500])->countAllResults()===2,'Both devices must acknowledge');
verify($db->table('sync_changes')->where(['tenant_id'=>1,'shop_id'=>1])->distinct()->select('caused_by_operation_id')
    ->get()->getNumRows()===100,'Publication count');
verify($db->table('sync_changes')->where(['tenant_id'=>1,'shop_id'=>null,'resource_type'=>'customer'])->countAllResults()===100,'Tenant customer feed');
verify(!$db->table('sync_changes')->where('tenant_id',2)->countAllResults(),'Foreign feed');
echo "Ledger and cursors matched.\n";
$access = new CommercialAccess($db,new AuditService($db,service('requestContext')));
$query = new SalesReportQuery($db,$access);
foreach ([1=>'100000.00',2=>'0.00'] as $id=>$expected) {
    $report = $query->show(new ShopContext($id,$id,$id,$id,'PRIMARY_OWNER'),[]);
    verify($report['sales']['amount']===$expected && $report['payments']['credit_amount']===$expected,'Sales report');
}
echo "Both online report queries matched.\n";
