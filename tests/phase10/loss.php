<?php
declare(strict_types=1);

use App\Modules\Device\Application\DeviceService;
use App\Modules\Sync\Application\RecoveryCheck;
use App\Support\Uuid;

if (!isset($db, $options) || PHP_SAPI !== 'cli') exit(2);
// Compare an intentionally incomplete second restore with the intact synthetic run.
$intact = Config\Database::connect(['database'=>'dt_wp12_restore'] + $options, false);
foreach ([$db,$intact] as $copy) {
    verify($copy->table('users')->where('username','wp12north')->countAllResults()===1 &&
        $copy->table('sales')->countAllResults()===100, 'Use only the WP12 rehearsal databases');
}
$device = $db->table('registered_devices')->where('display_name','P')->get()->getRowArray();
$prior = $intact->table('sync_receipts')->whereIn('client_sequence',[49,50])->orderBy('client_sequence')->get()->getResultArray();
verify(count($prior)===2 && $db->table('sync_receipts')->countAllResults()===99 &&
    !$db->table('sync_receipts')->where('client_sequence',50)->countAllResults(),'Missing-receipt fixture');
$records = array_map(fn ($r)=>(object)['id'=>$r['operation_id'],'hash'=>bin2hex($r['payload_hash'])],$prior);
$generation = Uuid::v4();
$db->transException(true)->transStart();
$db->table('sync_generations')->where('status','ACTIVE')->update(['status'=>'RETIRED']);
$db->table('sync_generations')->insert(['generation_uuid'=>$generation,'status'=>'ACTIVE',
    'activated_at'=>$now,'created_at'=>$now,'reason'=>'WP12 isolated recovery rehearsal']);
verify($db->transComplete(),'Generation change');
$devices = new DeviceService($db,$access,$audit,$changes);
$proof = $devices->recover($actor,$device['public_id'],['device_uuid'=>$device['device_uuid'],
    'reason'=>'Test recovery on the synthetic restore'])['cookie_value'];
$grant = $trust->issue($actor,$proof,null);
$result = (new RecoveryCheck($db,$trust,$changes))->run($actor,$proof,[
    'marker'=>$grant['marker'],'provision_id'=>$grant['id'],'records'=>$records]);
verify($result['generation']===$generation && !$result['continuous'] && $result['last']==='100','Gap must hold');
verify(array_column($result['results'],'state')===['ACCEPTED','REVIEW'],'Ambiguous restore');
verify($db->table('sales')->countAllResults()===100 && $db->table('sync_receipts')->countAllResults()===99,
    'Recovery must not post');
echo "49 matched, 50 held for review. Preserved 100 sales and 99 receipts.\n";
