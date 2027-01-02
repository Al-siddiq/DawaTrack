<?php
declare(strict_types=1);

use App\Modules\Audit\Application\AuditService;
use App\Modules\Device\Application\OfflineTrust;
use App\Modules\FinancialMovement\Application\MovementRecordingService;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sync\Application\{ChangeSequenceService,OperationExchange,RecoveryCheck,ShopDownload,TradingOperations};
use App\Modules\Sync\Domain\OperationEnvelope;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\{Uuid,UtcTimestamp};

if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['seed','exercise','check','loss'], true)) exit(2);
require dirname(__DIR__,2) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';
function verify(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$seed = $argv[1] === 'seed';
$name = $seed ? 'dt_wp12_seed' : ($argv[1] === 'loss' ? 'dt_wp12_loss' : 'dt_wp12_restore');
$options = array_replace(config('Database')->default, [
    'DSN'=>'', 'DBDriver'=>'MySQLi', 'hostname'=>'127.0.0.1', 'port'=>(int)getenv('WP12_PORT'),
    'username'=>getenv('WP12_USER'), 'password'=>getenv('WP12_PASSWORD') ?: '', 'database'=>$name,
    'DBPrefix'=>'', 'failover'=>[], 'DBDebug'=>true,
]);
verify($options['port'] > 0 && $options['username'] && ENVIRONMENT === 'testing', 'Use the disposable MySQL lab.');
$db = Config\Database::connect($options, false);
verify($db->query('SELECT DATABASE() AS db')->getRowArray()['db'] === $name, 'Wrong database');
$db->query("SET time_zone = '+00:00'");
$now = UtcTimestamp::now();
$times = ['created_at'=>$now,'updated_at'=>$now];
$creator = ['created_by_user_id'=>1] + $times;
if ($seed) {
    foreach (['users','tenants','shops','products','customers','registered_devices'] as $table) {
        verify(!$db->table($table)->countAllResults(), 'Use an empty lab after migrations and PhaseOneSeeder.');
    }
    $db->transException(true)->transStart();
    $plan = $db->table('subscription_plans')->where('code','STARTER')->get()->getRowArray();
    foreach ([1=>'North',2=>'South'] as $id=>$label) {
        $author = ['created_by_user_id'=>$id] + $times;
        $db->table('users')->insert(['id'=>$id,'username'=>'wp12'.strtolower($label),'active'=>1] + $times);
        $db->table('tenants')->insert(['id'=>$id,'public_id'=>Uuid::v4(),'legal_or_business_name'=>'Test '.$label,
            'status'=>'ACTIVE','activated_at'=>$now] + $author);
        $db->table('shops')->insert(['id'=>$id,'public_id'=>Uuid::v4(),'tenant_id'=>$id,'name'=>'Test '.$label,
            'address_line_1'=>'Synthetic shop','city_town'=>'Keffi','state_region'=>'Nasarawa','activated_at'=>$now] + $times);
        $db->table('tenant_memberships')->insert(['id'=>$id,'public_id'=>Uuid::v4(),'tenant_id'=>$id,'user_id'=>$id,
            'role'=>'PRIMARY_OWNER','activated_at'=>$now] + $author);
        $db->table('subscriptions')->insert(['tenant_id'=>$id,'public_id'=>Uuid::v4(),'subscription_plan_id'=>$plan['id'],
            'entitlement_type'=>'PAID','starts_at'=>$now,'ends_at'=>'2099-01-01 00:00:00',
            'plan_code_snapshot'=>'STARTER','max_active_staff_snapshot'=>2,'price_amount_snapshot'=>'5000.00',
            'created_by_user_id'=>$id,'created_at'=>$now]);
    }
    for ($i=1;$i<=1001;$i++) {
        $scope = $i === 1001 ? 2 : 1;
        $products[] = ['id'=>$i,'public_id'=>Uuid::v4(),'tenant_id'=>$scope,'name'=>"Item $i",'normalized_name'=>"item $i",
            'unit_name'=>'pack','current_selling_price'=>'1000.00','created_by_user_id'=>$scope] + $times;
        $stock[] = ['product_id'=>$i,'tenant_id'=>$scope,'shop_id'=>$scope,'expected_quantity'=>'10.0000',
            'cost_basis_state'=>'VALID','average_unit_cost'=>'500.000000'] + $times;
        if ($i<=200) $customers[] = ['tenant_id'=>1,'public_id'=>Uuid::v4(),'display_name'=>"Buyer $i"] + $creator;
    }
    $db->table('products')->insertBatch($products);
    $db->table('stock_positions')->insertBatch($stock);
    $db->table('customers')->insertBatch($customers);
    verify($db->transComplete(), 'Seed failed');
    echo "Seeded two independent shops. No account passwords or device proofs.\n";
    exit;
}

if ($argv[1] === 'check') {
    require __DIR__.'/check.php';
    exit;
}

config('Encryption')->key = random_bytes(32);
$request = service('requestContext');
$audit = new AuditService($db,$request);
$access = new CommercialAccess($db,$audit);
$changes = new ChangeSequenceService($db,$request);
$trust = new OfflineTrust($db,$access,$audit);
$download = new ShopDownload($db,$access,$trust,$changes);
$exchange = new OperationExchange($db,$audit,$changes,
    new MovementRecordingService($db,$access,$audit,$changes,$request),
    new TradingOperations($db,$access,$audit,$changes,$request));
$actor = new ShopContext(1,1,1,1,'PRIMARY_OWNER');
if ($argv[1] === 'loss') {
    require __DIR__.'/loss.php';
    exit;
}

verify(!$db->table('registered_devices')->countAllResults() && $db->table('products')->countAllResults() === 1001,
    'Use a new restore of the lab seed.');
$epoch = $db->table('sync_generations')->where('status','ACTIVE')->get()->getRowArray()['generation_uuid'];
$products = $db->table('products')->orderBy('id')->get()->getResultArray();
$customers = $db->table('customers')->orderBy('id')->get()->getResultArray();
foreach (['P','Q'] as $phone) {
    $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $device = Uuid::v4();
    $proof = $device.'.'.$secret;
    $db->table('registered_devices')->insert(['public_id'=>$device,'device_uuid'=>Uuid::v4(),'tenant_id'=>1,'shop_id'=>1,
        'display_name'=>$phone,'credential_hash'=>hash('sha256',$secret),'registered_by_user_id'=>1,'registered_at'=>$now,
        'last_validated_at'=>$now] + $times);
    $grant = $trust->issue($actor,$proof,null);
    $scope = ['provision_id'=>$grant['id'],'marker'=>$grant['marker']];
    $sync = new RecoveryCheck($db,$trust,$changes);
    verify($sync->run($actor,$proof,$scope)['last'] === '0', 'Unexpected prior sequence');
    $snapshot = function (int $bills) use ($actor,$proof,$scope,$phone,$download,$products) {
        $counts = ['products'=>0,'customers'=>0,'bills'=>0];
        $bytes = 0;
        $start = hrtime(true);
        $token = null;
        for ($step=0;$step<60;$step++) {
            $page = $download->run($actor,$proof,$token ? 'pull' : 'bootstrap',$scope+['token'=>$token]);
            $bytes += strlen(json_encode($page,JSON_THROW_ON_ERROR));
            $token = $page['token'];
            if ($page['complete']) break;
            if ($page['group']) $counts[$page['group']] += count($page['rows']);
            verify(!in_array($products[1000]['public_id'],array_column($page['rows'],'id'),true),'Foreign item');
        }
        verify($page['complete'] && $counts === ['products'=>1000,'customers'=>200,'bills'=>$bills], 'Snapshot counts');
        $ack = $download->run($actor,$proof,'acknowledge',$scope+['token'=>$token]);
        verify($ack['acknowledged'] === $page['cursor'], 'Cursor mismatch');
        printf("%s %s bytes=%d ms=%.1f cursor=%s\n",$phone,json_encode($counts),$bytes,(hrtime(true)-$start)/1e6,$page['cursor']);
    };
    $snapshot($phone === 'P' ? 0 : 100);
    if ($phone === 'Q') break;
    $start = hrtime(true);
    for ($i=0;$i<100;$i++) {
        $cmd = ['protocol'=>1,'version'=>1,'type'=>'sale.complete','operation_id'=>Uuid::v4(),'resource_id'=>Uuid::v4(),
            'device_id'=>$device,'provision_id'=>$grant['id'],'provision_version'=>$grant['version'],'generation'=>$epoch,
            'client_sequence'=>(string)($i+1),'client_occurred_at'=>UtcTimestamp::now(),'device_local_offset_minutes'=>60,
            'depends_on'=>[],'payload'=>['cash_amount'=>'0.00','transfer_amount'=>'0.00','customer_public_id'=>$customers[$i]['public_id'],
                'items'=>[['public_id'=>Uuid::v4(),'line_number'=>1,'product_public_id'=>$products[$i]['public_id'],
                    'quantity'=>'1.0000','observed_price'=>'1000.00','observed_unit'=>'pack','unit_selling_price'=>'1000.00']]]];
        $message = OperationEnvelope::read(json_encode(['command'=>$cmd,'grant_evidence'=>$grant['evidence']],JSON_THROW_ON_ERROR));
        $result = $exchange->run($actor,$proof,$message,false);
        verify($result['state']==='ACCEPTED',$result['code']);
        if ($i===0) verify($exchange->run($actor,$proof,$message,true)===$result && $exchange->run($actor,$proof,$message,false)===$result,'Replay');
    }
    printf("100 posts and two retries ms=%.1f\n",(hrtime(true)-$start)/1e6);
    verify($sync->run($actor,$proof,$scope)['last']==='100','Sequence');
    $snapshot(100);
}
