<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Device\Application\DeviceService;
use App\Modules\Device\Application\OfflineTrust;
use App\Modules\Platform\Application\PlatformAccessQuery;
use App\Modules\Sales\Application\CommercialAccess;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\TenantShop\Application\{PlatformAccessReview, PlatformLifecycleService};
use App\Modules\TenantShop\Infrastructure\ShopContext;
use App\Support\Uuid;
use CodeIgniter\Database\SQLite3;
use CodeIgniter\Test\CIUnitTestCase;

// SQLite emulates selected MySQL metadata and decimal formats. Row-lock concurrency requires MySQL.
foreach (['Builder', 'Result'] as $component) {
    class_alias('CodeIgniter\\Database\\SQLite3\\' . $component, 'AccessOps' . $component);
}

final class AccessOpsConnection extends SQLite3\Connection
{
    protected function execute(string $sql)
    {
        if (str_contains($sql, 'information_schema.REFERENTIAL_CONSTRAINTS')) {
            if (str_contains($sql, 'fk_variances_cash_count')) {
                return parent::execute("SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8");
            }
            return parent::execute("SELECT 'fk_audit_events_device' AS CONSTRAINT_NAME");
        }
        if (str_ends_with($sql, ' new_average')) {
            $sql = "SELECT printf('%.4f',new_quantity) new_quantity,printf('%.6f',new_average) new_average FROM ($sql)";
        }
        if (str_starts_with($sql, 'SELECT CAST(') && str_ends_with($sql, ' value')) {
            $sql = "SELECT printf('%.4f',value) value FROM ($sql)";
        }
        $sql = preg_replace('/JSON_UNQUOTE\((JSON_EXTRACT\([^)]+\))\)/','$1',$sql);
        $sql = str_replace(' <=> ', ' IS ', $sql);
        // Match the DECIMAL string representation of MySQL for the small whole-naira fixtures.
        if (str_starts_with($sql, 'SELECT CAST(') && str_ends_with($sql, ' quantity')) {
            $sql = "SELECT printf('%.4f'," . substr($sql, 7, -9) . ') quantity';
        }
        if (str_starts_with($sql, 'SELECT COALESCE(SUM(amount),0.00) amount FROM debt_payment_allocations')) {
            $sql = str_replace('COALESCE(SUM(amount),0.00)', "printf('%.2f',SUM(amount))", $sql);
        }
        if (str_starts_with($sql, 'SELECT b.* FROM (WITH adjustment_totals')) {
            $sql = str_replace('SELECT b.*', "SELECT b.id,b.public_id,b.due_date,b.posted_at,
                printf('%.2f',b.original_amount) original_amount,printf('%.2f',b.adjusted_amount) adjusted_amount,
                printf('%.2f',b.outstanding_amount) outstanding_amount,printf('%.2f',b.collected_amount) collected_amount,
                printf('%.2f',b.adjustment_delta) adjustment_delta,b.invalid_balance", $sql);
        }
        return parent::execute(preg_replace('/\s+FOR UPDATE$/', '', $sql));
    }
}

final class PlatformAccessTest extends CIUnitTestCase
{
    private AccessOpsConnection $connection;
    private PlatformLifecycleService $service;
    private DeviceService $devices;
    private string $tenant;
    private string $shop;
    private string $device;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->connection = new AccessOpsConnection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        foreach ([
            'tenants' => 'id, public_id, status, status_reason, activated_at, suspended_at, closed_at, updated_at',
            'shops' => 'id, tenant_id, public_id, status, activated_at, deactivated_at, updated_at',
            'auth_groups_users' => 'user_id, "group"',
            'subscription_plans' => 'id, name',
            'subscriptions' => 'id, tenant_id, public_id, subscription_plan_id, entitlement_type, starts_at, ends_at, plan_code_snapshot, max_active_staff_snapshot, price_amount_snapshot, currency_code, external_reference, reason, created_at, supersedes_subscription_id',
            'subscription_events' => 'tenant_id, subscription_id, previous_subscription_id, event_type, effective_at',
            'audit_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id, shop_id, actor_type, actor_user_id, actor_membership_id, actor_device_id, action_code, category, resource_type, resource_public_id, reason, change_metadata, caused_by_audit_event_id, correlation_id, sync_operation_id, ip_address, user_agent_hash, occurred_at, created_at',
            'sync_generations' => 'id, generation_uuid, status, activated_at',
            'sync_changes' => 'change_sequence INTEGER PRIMARY KEY, sync_generation_id, tenant_id, shop_id, resource_type, resource_public_id, change_kind, changed_at, caused_by_operation_id, correlation_id',
            'registered_devices' => 'id INTEGER PRIMARY KEY, public_id, device_uuid, tenant_id, shop_id, display_name, status, credential_hash, registered_by_user_id, registered_at, last_validated_at, offline_trust_expires_at, last_sync_started_at, last_sync_completed_at, last_seen_at, revoked_at, revoked_by_user_id, revocation_reason, created_at, updated_at',
        ] as $table => $columns) {
            $db->query("CREATE TABLE $table ($columns)");
        }
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin')");
        $db->query("INSERT INTO sync_generations VALUES (1,?,'ACTIVE','start')", [Uuid::v4()]);
        $db->query("INSERT INTO tenants (id,public_id,status) VALUES (1,?,'ACTIVE')", [$this->tenant = Uuid::v4()]);
        $db->query("INSERT INTO shops (id,tenant_id,public_id,status) VALUES (2,1,?,'ACTIVE')", [$this->shop = Uuid::v4()]);
        $db->query("INSERT INTO registered_devices (tenant_id,shop_id,public_id,status,credential_hash,updated_at)
            VALUES (1,2,?,'ACTIVE','hidden','first')", [$this->device = Uuid::v4()]);
        $context = service('requestContext');
        $audit = new AuditService($db, $context);
        $this->service = new PlatformLifecycleService($db, $audit);
        $this->devices = new DeviceService($db, new CommercialAccess($db, $audit), $audit, new ChangeSequenceService($db, $context));
    }

    private function input(): array
    {
        return ['confirmed' => true, 'reason' => 'Operator request', 'tenant_public_id' => $this->tenant,
            'version' => PlatformAccessReview::read($this->connection, $this->tenant)->version()];
    }

    private function rejects(callable $action, int $status): void
    {
        try {
            $action();
            self::fail('Operation unexpectedly succeeded.');
        } catch (ApiException $e) {
            self::assertSame($status, $e->status);
        }
    }

    public function testLifecycleAndStaleReview(): void
    {
        $gate = new AccessGate($this->connection);
        $first = $this->input();
        $this->service->tenant($this->tenant, 'suspend', 9, $first);
        self::assertSame('BLOCKED', $gate->evaluate(1, 2)->mode);
        $this->rejects(fn () => $this->service->tenant($this->tenant, 'close', 9, $first), 409);
        $this->service->tenant($this->tenant, 'reactivate', 9, $this->input());
        self::assertSame('READ_ONLY', $gate->evaluate(1, 2)->mode);
        $this->service->shop($this->shop, 'deactivate', 9, $this->input());
        self::assertSame('BLOCKED', $gate->evaluate(1, 2)->mode);
        $this->service->shop($this->shop, 'reactivate', 9, $this->input());
        $this->service->tenant($this->tenant, 'close', 9, $this->input());
        self::assertSame('CLOSED', $gate->evaluate(1, 2)->mode);
        $this->rejects(fn () => $this->service->tenant($this->tenant, 'reactivate', 9, $this->input()), 409);
        $this->rejects(fn () => $this->service->shop($this->shop, 'deactivate', 9, $this->input()), 409);
        $result = (new PlatformAccessQuery($this->connection))->find($this->tenant, []);
        self::assertCount(5, $result['history']);
        self::assertSame('tenant.close', $result['history'][0]['action_code']);
        self::assertNotNull($result['last_change_at']);
        self::assertSame(5, $this->connection->table('sync_changes')->countAll());
    }

    public function testInvalidRequests(): void
    {
        foreach ([['confirmed' => 'true'], ['reason' => '  '], ['reason' => str_repeat('a', 501)], ['id' => 1]] as $bad) {
            $this->rejects(fn () => $this->service->tenant($this->tenant, 'close', 9, $bad + $this->input()), 422);
        }
        $this->rejects(fn () => $this->service->shop(Uuid::v4(), 'deactivate', 9, $this->input()), 409);
        $this->rejects(fn () => $this->service->tenant($this->tenant, 'reactivate', 9, $this->input()), 409);
        self::assertSame(0, $this->connection->table('audit_events')->countAll());
    }

    public function testDeviceScopeEvidenceAndReplay(): void
    {
        $foreign = Uuid::v4();
        $this->connection->query("INSERT INTO registered_devices (tenant_id,shop_id,public_id,status) VALUES (3,4,?,'ACTIVE')", [$foreign]);
        $input = $this->input() + ['expected_updated_at' => 'first'];
        $this->rejects(fn () => $this->devices->platformRevoke($this->tenant, $foreign, 9, $input), 404);
        $this->rejects(fn () => $this->devices->platformRevoke($this->tenant, $this->device, 9, ['expected_updated_at' => 'old'] + $input), 409);
        $this->devices->platformRevoke($this->tenant, $this->device, 9, $input);
        $this->rejects(fn () => $this->devices->platformRevoke($this->tenant, $this->device, 9, $input), 409);
        $data = (new PlatformAccessQuery($this->connection))->find($this->tenant, []);
        self::assertSame(1, $data['inventory']['pagination']['total']);
        $row = $data['inventory']['devices'][0];
        self::assertSame('REVOKED', $row['status']);
        self::assertSame('Operator request', $row['revocation_reason']);
        foreach (['id', 'credential_hash', 'device_uuid', 'tenant_id', 'shop_id', 'revoked_by_user_id'] as $field) {
            self::assertArrayNotHasKey($field, $row);
        }
        self::assertSame(1, $this->connection->table('audit_events')->countAll());
        self::assertSame(1, $this->connection->table('sync_changes')->countAll());
    }

    public function testOfflineCutoff(): void
    {
        $now = '2026-12-30 10:00:00.000000';
        $early = '2026-12-31 00:00:00.000000';
        self::assertSame($early, OfflineTrust::deadline($now, $early));
        self::assertSame('2027-01-02 10:00:00.000000', OfflineTrust::deadline($now, '2028-01-01'));
        $this->rejects(fn () => OfflineTrust::deadline($now, $now), 403);
    }

    public function testOfflineTrustAndRevocation(): void
    {
        $db = $this->connection;
        $db->query('CREATE TABLE tenant_memberships (id, tenant_id, user_id, role, status)');
        $db->query("INSERT INTO tenant_memberships VALUES (3,1,4,'STAFF','ACTIVE')");
        $db->query('CREATE TABLE users (id,active,deleted_at)');
        $db->query('INSERT INTO users VALUES (4,1,NULL)');
        $db->query('CREATE TABLE membership_permission_grants (membership_id,tenant_id,permission_code,revoked_at)');
        $db->query("INSERT INTO membership_permission_grants VALUES (3,1,'sale.view',NULL)");
        $db->query('CREATE TABLE offline_user_provisions (id INTEGER PRIMARY KEY, public_id,tenant_id,shop_id,
            registered_device_id,membership_id,user_id,status,provision_version,validated_at,offline_authorized_until,
            permissions_snapshot_hash,revoked_at,created_at,updated_at)');
        $db->query("INSERT INTO subscription_plans VALUES (5,'Starter')");
        $db->query("INSERT INTO subscriptions (id,tenant_id,subscription_plan_id,starts_at,ends_at,plan_code_snapshot)
            VALUES (1,1,5,'2000-01-01','2099-01-01','STARTER')");
        $secret = str_repeat('x', 43);
        $db->query('UPDATE registered_devices SET credential_hash=?', [hash('sha256', $secret)]);
        $proof = $this->device . '.' . $secret;
        $context = new ShopContext(1, 2, 3, 4, 'STAFF');
        $audit = new AuditService($db, service('requestContext'));
        $trust = new OfflineTrust($db, new CommercialAccess($db, $audit), $audit);
        $this->rejects(fn () => $trust->issue($context, null, null), 409);
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $first = $trust->issue($context, $proof, null);
            self::assertSame(['sale.view'], $first['rights']['permissions']);
            self::assertSame([$first['marker']], $trust->status($context, $proof)['markers']);
            $next = $trust->issue($context, $proof, $first['id']);
            self::assertSame('2', $next['version']);
            self::assertSame($first['profile_key'], $next['profile_key']);
            self::assertNotSame($first['marker'], $next['marker']);
            $claims = json_decode(service('encrypter')->decrypt(base64_decode($first['evidence'])), true);
            self::assertSame(1, $claims['provision_version']);
            $db->query("UPDATE membership_permission_grants SET revoked_at='now'");
            self::assertSame([], $trust->status($context, $proof)['markers']);
            $this->devices->platformRevoke($this->tenant, $this->device, 9, $this->input() + ['expected_updated_at' => 'first']);
            self::assertSame('REVOKED', $db->table('offline_user_provisions')->get()->getRowArray()['status']);
            $this->rejects(fn () => $trust->issue($context, $proof, null), 409);
        } finally {
            $config->key = $original;
            \Config\Services::resetSingle('encrypter');
        }
    }

    private function scopedDevice(): array
    {
        $db = $this->connection;
        $db->query('CREATE TABLE tenant_memberships (id, tenant_id, user_id, role, status)');
        $db->query("INSERT INTO tenant_memberships VALUES (3,1,4,'STAFF','ACTIVE')");
        $db->query('CREATE TABLE users (id,active,deleted_at)');
        $db->query('INSERT INTO users VALUES (4,1,NULL)');
        $db->query('CREATE TABLE membership_permission_grants (membership_id,tenant_id,permission_code,revoked_at)');
        foreach (['inventory.view', 'customer.view', 'debt.view', 'sale.view'] as $permission) {
            $db->query('INSERT INTO membership_permission_grants VALUES (3,1,?,NULL)', [$permission]);
        }
        $db->query('CREATE TABLE offline_user_provisions (id INTEGER PRIMARY KEY, public_id,tenant_id,shop_id,
            registered_device_id,membership_id,user_id,status,provision_version,validated_at,offline_authorized_until,
            permissions_snapshot_hash,revoked_at,created_at,updated_at)');
        $db->query("INSERT INTO subscription_plans VALUES (5,'Starter')");
        $db->query("INSERT INTO subscriptions (id,tenant_id,subscription_plan_id,starts_at,ends_at,plan_code_snapshot)
            VALUES (1,1,5,'2000-01-01','2099-01-01','STARTER')");
        foreach ([
            'device_sync_cursors' => 'registered_device_id,sync_generation_id,tenant_id,shop_id,last_delivered_sequence,last_acknowledged_sequence DEFAULT 0,last_acknowledged_at,last_pull_at,updated_at',
            'reconciliation_sessions' => 'public_id,tenant_id,shop_id,scope,control_kind,status,started_by_user_id',
            'shop_branding_profiles' => 'tenant_id,shop_id,brand_display_name,theme_colour,configuration_version',
            'shop_brand_assets' => 'tenant_id,shop_id,is_active,asset_type,public_id,content_sha256',
            'products' => 'id INTEGER PRIMARY KEY,public_id,tenant_id,status,name,unit_name,current_selling_price,updated_at',
            'stock_positions' => 'tenant_id,shop_id,product_id,expected_quantity',
            'customers' => 'id,tenant_id,public_id,display_name,status,phone,notes',
            'receivables' => 'id,public_id,customer_id,sale_id,tenant_id,shop_id,due_date,occurred_at,posted_at,original_amount',
            'sales' => 'id,tenant_id,shop_id,status,kind',
            'receivable_adjustments' => 'tenant_id,shop_id,receivable_id,amount_delta',
            'debt_payment_allocations' => 'tenant_id,shop_id,receivable_id,debt_payment_id,amount',
            'debt_payments' => 'id,tenant_id,shop_id,customer_id,reversal_of_debt_payment_id',
        ] as $table => $columns) {
            $db->query("CREATE TABLE $table ($columns)");
        }
        $db->query("INSERT INTO customers VALUES (1,1,?,'Buyer','ACTIVE','private','secret')", [Uuid::v4()]);
        $db->query("INSERT INTO sales VALUES (1,1,2,'POSTED','SALE')");
        $db->query("INSERT INTO receivables VALUES (1,?,1,1,1,2,NULL,NULL,NULL,10)", [Uuid::v4()]);
        $db->query("INSERT INTO shop_branding_profiles VALUES (1,2,'Keffi','#155D46',1)");
        for ($i = 0; $i < 52; $i++) {
            $db->query("INSERT INTO products (public_id,tenant_id,status,name) VALUES (?,?,'ACTIVE',?)", [Uuid::v4(), $i ? 1 : 7, $i ? 'Item' : 'Other']);
        }
        $secret = str_repeat('x', 43);
        $db->query('UPDATE registered_devices SET credential_hash=?', [hash('sha256', $secret)]);
        $proof = $this->device . '.' . $secret;
        $context = new ShopContext(1, 2, 3, 4, 'STAFF');
        $audit = new AuditService($db, service('requestContext'));
        $access = new CommercialAccess($db, $audit);
        $trust = new OfflineTrust($db, $access, $audit);
        return [$db, $context, $proof, $audit, $access, $trust];
    }

    private function exchangeFixture(): array
    {
        [$db, $context, $proof, $audit, $access, $trust] = $this->scopedDevice();
        $db->query("INSERT INTO membership_permission_grants VALUES (3,1,'financial.view',NULL),(3,1,'financial.record',NULL)");
        $db->query('ALTER TABLE offline_user_provisions ADD COLUMN minimum_valid_version INTEGER DEFAULT 1');
        $db->query('ALTER TABLE device_sync_cursors ADD COLUMN id INTEGER DEFAULT 1');
        $db->query('ALTER TABLE device_sync_cursors ADD COLUMN last_pushed_client_sequence INTEGER DEFAULT 0');
        $db->query('INSERT INTO device_sync_cursors (registered_device_id,sync_generation_id) VALUES (1,1)');
        $db->query('CREATE TABLE financial_movements (public_id UNIQUE,tenant_id,shop_id,created_by_user_id,movement_type,
            channel,amount_delta,description,external_reference,reversal_of_movement_id,replacement_for_movement_id,
            occurred_at,posted_at,created_at,correlation_id)');
        $db->query('CREATE TABLE sync_receipts (operation_id UNIQUE,tenant_id,shop_id,registered_device_id,
            actor_user_id,actor_membership_id,offline_user_provision_id,provision_version,offline_authorized_until,
            operation_type,payload_hash BLOB,client_sequence INTEGER,client_occurred_at,device_local_offset_minutes,
            state,outcome_code,outcome_detail,resource_type,resource_public_id,server_accepted_at,completed_at,
            sync_generation_id,created_at,updated_at,UNIQUE(registered_device_id,client_sequence))');
        $request = service('requestContext');
        $changes = new ChangeSequenceService($db, $request);
        $service = new \App\Modules\Sync\Application\OperationExchange($db, $audit, $changes,
            new \App\Modules\FinancialMovement\Application\MovementRecordingService($db, $access, $audit, $changes, $request),
            new \App\Modules\Sync\Application\TradingOperations($db, $access, $audit, $changes, $request));
        return [$db, $context, $proof, $trust, $service, $audit, $changes, $request];
    }

    public function testOfflineMovements(): void
    {
        [$db, $context, $proof, $trust, $service, $audit, $changes, $request] = $this->exchangeFixture();
        $db->query("INSERT INTO membership_permission_grants VALUES (3,1,'inventory.intake',NULL),(3,1,'inventory.adjust',NULL)");
        $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN id');
        $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN cutoff_at');
        $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN finalized_at');
        $db->query("INSERT INTO reconciliation_sessions (id,tenant_id,shop_id,scope,control_kind,status)
            VALUES (1,1,2,'CASH','OPENING','FINALIZED')");
        $db->query('DROP TABLE stock_positions');
        foreach ([
            'stock_positions' => 'product_id,expected_quantity,cost_basis_state,average_unit_cost,last_movement_id,version,updated_at',
            'stock_movements' => 'public_id,product_id,stock_position_id,movement_type,quantity_delta,unit_cost_basis,
                quantity_before,quantity_after,average_cost_before,average_cost_after,source_kind,stock_intake_item_id,
                occurred_at,posted_at,created_by_user_id,correlation_id,created_at,reason_code,reason_text',
            'stock_intakes' => 'public_id,intake_kind,status,reference,notes,occurred_at,device_local_offset_minutes,created_by_user_id,
                created_at,updated_at,posted_at,posted_by_user_id,correlation_id,replacement_for_intake_id',
            'stock_intake_items' => 'public_id,stock_intake_id,product_id,quantity,unit_cost,line_cost_amount,line_number,created_at,updated_at',
        ] as $table => $columns) {
            $db->query("CREATE TABLE $table (id INTEGER PRIMARY KEY,tenant_id,shop_id,$columns)");
        }
        $db->query('CREATE TABLE reconciliation_device_acknowledgements (reconciliation_session_id,tenant_id,shop_id,
                registered_device_id,readiness_status)');
        $products = [2 => Uuid::v4(), 3 => Uuid::v4()];
        foreach ($products as $id => $public) {
            $db->query("UPDATE products SET public_id=?,unit_name='bag',updated_at='v1' WHERE id=?", [$public, $id]);
            $db->query("INSERT INTO stock_positions VALUES (?,1,2,?,'2.0000','VALID','100.000000',NULL,1,NULL)", [$id,$id]);
        }
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($context, $proof, null);
            $generation = $db->table('sync_generations')->get()->getRowArray()['generation_uuid'];
            $message = static function ($n, $type, $payload) use (&$grant, $generation) {
                $cmd = ['protocol' => 1, 'version' => 1, 'operation_id' => Uuid::v4(), 'resource_id' => Uuid::v4(),
                    'device_id' => $grant['device'], 'provision_id' => $grant['id'], 'provision_version' => $grant['version'],
                    'generation' => $generation, 'client_sequence' => (string) $n, 'device_local_offset_minutes' => 60,
                    'client_occurred_at' => $grant['server_time'], 'depends_on' => [], 'type' => $type, 'payload' => $payload];
                return \App\Modules\Sync\Domain\OperationEnvelope::read(json_encode(['command'=>$cmd, 'grant_evidence'=>$grant['evidence']]));
            };
            $send = fn ($msg) => $service->run($context, $proof, $msg, false);
            $stock = ['product_public_id'=>$products[2], 'observed_unit'=>'bag', 'observed_version'=>'v1', 'quantity'=>'2.0000'];
            $delivery = ['intake_kind'=>'RECEIPT', 'items'=>[
                $stock + ['line_number'=>1, 'unit_cost'=>'200.000000'],
                ['product_public_id'=>$products[3], 'line_number'=>2, 'unit_cost'=>'300.000000'] + $stock,
            ]];
            $this->rejects(fn () => $message(1, 'intake.receive', ['intake_kind'=>'OPENING'] + $delivery), 422);
            $bad = $delivery;
            $bad['items'][1]['observed_unit'] = 'carton';
            self::assertSame('PRODUCT_CHANGED', $send($message(1, 'intake.receive', $bad))['code']);
            foreach (['stock_intakes','stock_intake_items','stock_movements'] as $table) {
                self::assertSame(0, $db->table($table)->countAllResults());
            }
            $entry = $message(2, 'intake.receive', $delivery);
            // Fail after the first product was written, then retry the unchanged command.
            $db->query("CREATE TRIGGER fail_second BEFORE INSERT ON stock_movements WHEN NEW.product_id=3
                BEGIN SELECT RAISE(ABORT,'second product'); END");
            try {
                $send($entry);
                self::fail('Both products must roll back.');
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException|\SQLite3Exception $error) {
                self::assertStringContainsString('second product', $error->getMessage());
            }
            $db->resetTransStatus();
            $db->query('DROP TRIGGER fail_second');
            self::assertSame(0, $db->table('stock_movements')->countAllResults());
            self::assertSame(0, $db->table('stock_intakes')->countAllResults());
            self::assertSame('2.0000', $db->table('stock_positions')->where('id', 2)->get()->getRowArray()['expected_quantity']);
            self::assertSame(1, $db->table('sync_receipts')->countAllResults());
            $result = $send($entry);
            self::assertSame('ACCEPTED', $result['state'], $result['code']);
            self::assertSame($result, $send($entry));
            self::assertSame($db->table('stock_intakes')->get()->getRowArray()['public_id'], $result['stock_intake_public_id']);
            self::assertSame(2, $db->table('stock_movements')->countAllResults());
            self::assertSame(5, $db->table('sync_changes')->where('caused_by_operation_id', $entry->command['operation_id'])->countAllResults());
            self::assertSame(1, $db->table('audit_events')->where('action_code', 'stock_intake.posted')->countAllResults());
            $position = fn () => $db->table('stock_positions')->where('id', 2)->get()->getRowArray();
            self::assertSame('4.0000', $position()['expected_quantity']);
            self::assertSame('150.000000', $position()['average_unit_cost']);
            $remove = fn ($n, $type) => $message($n, 'stock.remove', $stock + ['reason'=>'Test removal', 'movement_type'=>$type]);
            foreach (['CORRECTION','MISSING_LOSS'] as $type) $this->rejects(fn () => $remove(3, $type), 422);
            foreach (['DAMAGED','EXPIRED','OWNER_WITHDRAWAL'] as $i => $type) {
                $cmd = $remove($i + 3, $type);
                $receipt = $send($cmd);
                self::assertSame($receipt, $send($cmd));
                self::assertSame('-2.0000', $db->table('stock_movements')->where('public_id', $receipt['stock_movement_public_id'])
                    ->get()->getRowArray()['quantity_delta']);
            }
            self::assertSame('RETAINED', $position()['cost_basis_state']);
            self::assertSame(0, $db->table('financial_movements')->countAllResults());
            $db->query("INSERT INTO reconciliation_sessions (id,tenant_id,shop_id,scope,status) VALUES (2,1,2,'STOCK','COUNTING')");
            self::assertSame('STOCK_CONTROL_ACTIVE', $send($remove(6, 'DAMAGED'))['code']);
            $cash = ['channel'=>'CASH','amount'=>'25.10','description'=>'Transport'];
            $staff = $message(7, 'money.withdraw', $cash);
            $this->rejects(fn () => $send($staff), 403);
            $db->query("UPDATE tenant_memberships SET role='PRIMARY_OWNER' WHERE id=3");
            $this->rejects(fn () => $send($staff), 403);
            $grant = $trust->issue($context, $proof, $grant['id']);
            $withdraw = $message(7, 'money.withdraw', $cash);
            self::assertSame('POSTED', $send($withdraw)['code']);
            self::assertSame('POSTED', $send($withdraw)['code']);
            $db->query("UPDATE reconciliation_sessions SET scope='CASH' WHERE id=2");
            self::assertSame('CASH_CONTROL_ACTIVE', $send($message(8, 'money.introduce', $cash))['code']);
            $transfer = $message(9, 'money.introduce', ['channel'=>'TRANSFER'] + $cash);
            self::assertSame('POSTED', $send($transfer)['code']);
            self::assertSame(['OWNER_WITHDRAWAL'=>'-25.10','OWNER_INTRODUCTION'=>'25.10'],
                array_column($db->table('financial_movements')->orderBy('rowid')->get()->getResultArray(), 'amount_delta', 'movement_type'));
            $db->query("UPDATE tenant_memberships SET role='STAFF' WHERE id=3");
            $this->rejects(fn () => $send($transfer), 403);

            // Compare the established online delivery and manual path on a separate synthetic position.
            $other = Uuid::v4();
            $db->query("UPDATE products SET public_id=?,unit_name='bag' WHERE id=4", [$other]);
            $db->query("INSERT INTO stock_positions VALUES (4,1,2,4,'2.0000','VALID','100.000000',NULL,1,NULL)");
            $drafts = new \App\Modules\Inventory\Application\IntakeDraftService($db, $audit);
            $id = $drafts->create($context, ['intake_kind'=>'RECEIPT']);
            $drafts->addItem($context, $id, ['product_public_id'=>$other, 'quantity'=>'2', 'unit_cost'=>'200', 'line_number'=>1]);
            (new \App\Modules\Inventory\Application\IntakePostingService($db, $audit, $changes, $request))->post($context, $id);
            $manual = new \App\Modules\Inventory\Application\ManualMovementService($db, $audit, $changes, $request);
            foreach (['DAMAGED','EXPIRED','OWNER_WITHDRAWAL'] as $type) {
                $manual->record($context, ['product_public_id'=>$other, 'quantity'=>'2', 'movement_type'=>$type, 'reason'=>'Test removal']);
            }
            $online = $db->table('stock_positions')->where('id', 4)->get()->getRowArray();
            foreach (['expected_quantity','cost_basis_state','average_unit_cost','version'] as $field) {
                self::assertSame($position()[$field], $online[$field]);
            }

            // An excluded phone returns while a full count is still open.
            $db->query("INSERT INTO reconciliation_device_acknowledgements VALUES (2,1,2,1,'EXCLUDED')");
            $db->query("UPDATE reconciliation_sessions SET public_id=?,scope='FULL',control_kind='STANDARD',cutoff_at=? WHERE id=2",
                [$lateId=Uuid::v4(),\App\Support\UtcTimestamp::now()]);
            $lateCash = $message(10,'money.expense',$cash);
            $lateStock = $remove(11,'DAMAGED');
            $this->rejects(fn () => $send($lateCash),503);
            self::assertSame(9,$db->table('sync_receipts')->countAllResults());
            $db->query("UPDATE reconciliation_sessions SET status='FINALIZED' WHERE id=2");
            $snapshot = $db->table('reconciliation_sessions')->where('id',2)->get()->getRowArray();
            foreach ([$lateCash,$lateStock] as $late) {
                $outcome = $send($late);
                self::assertSame('ACCEPTED',$outcome['state'],$outcome['code']);
                self::assertSame($outcome,$send($late));
            }
            self::assertSame(2,$db->table('audit_events')->where(['resource_public_id'=>$lateId,
                'action_code'=>'reconciliation.late_operation_associated'])->countAllResults());
            self::assertSame($snapshot,$db->table('reconciliation_sessions')->where('id',2)->get()->getRowArray());

        } finally {
            $config->key = $original;
        }
    }

    public function testOfflineCreditChain(): void
    {
        [$db, $context, $proof, $trust, $service, $audit, $changes, $request] = $this->exchangeFixture();
        $db->query('CREATE TABLE sync_review_evidence (operation_id PRIMARY KEY,sealed_command)');
        $db->query('CREATE TABLE sync_resolutions (operation_id PRIMARY KEY,decision_id UNIQUE,tenant_id,shop_id,
            reviewer_membership_id,reviewer_user_id,decision,reason,result_id,decided_at)');
        $db->query('ALTER TABLE device_sync_cursors ADD COLUMN reported_at');
        $db->query('ALTER TABLE device_sync_cursors ADD COLUMN reported_pending');
        $db->query('UPDATE device_sync_cursors SET tenant_id=1,shop_id=2');
        foreach (['sale.record', 'customer.manage', 'debt.payment.record'] as $right) {
            $db->query('INSERT INTO membership_permission_grants VALUES (3,1,?,NULL)', [$right]);
        }
        $db->query("ALTER TABLE shops ADD COLUMN timezone_name DEFAULT 'Africa/Lagos'");
        $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN id');
        $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN finalized_at');
        $db->query("ALTER TABLE reconciliation_sessions ADD COLUMN cutoff_at");
        $db->query("INSERT INTO reconciliation_sessions (id,tenant_id,shop_id,scope,control_kind,status) VALUES (1,1,2,'CASH','OPENING','FINALIZED')");
        foreach ([
            'stock_positions' => 'product_id,expected_quantity,cost_basis_state,average_unit_cost,last_movement_id,version,updated_at',
            'stock_movements' => 'public_id,product_id,stock_position_id,movement_type,quantity_delta,unit_cost_basis,quantity_before,
                quantity_after,average_cost_before,average_cost_after,source_kind,sale_item_id,occurred_at,posted_at,created_by_user_id,correlation_id,created_at',
            'sales' => 'public_id,kind,status,created_by_user_id,customer_id,occurred_at,device_local_offset_minutes,created_at,updated_at,
                replacement_for_sale_id,reversal_of_sale_id,original_sale_id,subtotal_amount,total_amount,received_amount_snapshot,
                credit_created_amount_snapshot,posted_at,posted_by_user_id,correlation_id',
            'sale_items' => 'public_id,product_id,sale_id,original_sale_item_id,quantity,unit_selling_price,line_sales_amount,
                line_number,line_cogs_amount,unit_cost_snapshot,created_at,updated_at',
            'sale_payments' => 'public_id,sale_id,direction,channel,amount,occurred_at,posted_at,created_by_user_id,correlation_id,created_at',
            'customers' => 'public_id,display_name,status,phone,notes,created_by_user_id,created_at,updated_at',
            'receivables' => 'public_id,customer_id,sale_id,due_date,occurred_at,posted_at,original_amount,created_by_user_id,created_at',
            'debt_payment_allocations' => 'receivable_id,debt_payment_id,amount,allocation_order,created_at',
            'debt_payments' => 'public_id,customer_id,channel,amount,external_reference,occurred_at,posted_at,created_by_user_id,
                reversal_of_debt_payment_id,correlation_id,created_at',
        ] as $table => $columns) {
            $db->query("DROP TABLE IF EXISTS $table");
            $db->query("CREATE TABLE $table (id INTEGER PRIMARY KEY,tenant_id,shop_id,$columns)");
        }
        $product = Uuid::v4();
        $db->query("UPDATE products SET public_id=?,unit_name='bag',current_selling_price='1000.00' WHERE id=2", [$product]);
        $db->query("INSERT INTO stock_positions VALUES (1,1,2,2,'10.0000','VALID','500.000000',NULL,1,NULL)");
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($context, $proof, null);
            $generation = $db->table('sync_generations')->get()->getRowArray()['generation_uuid'];
            $make = fn ($n, $type, $payload, $deps = []) => ['protocol' => 1, 'version' => 1, 'operation_id' => Uuid::v4(),
                'resource_id' => Uuid::v4(), 'device_id' => $this->device, 'provision_id' => $grant['id'], 'provision_version' => '1',
                'generation' => $generation, 'client_sequence' => (string) $n, 'device_local_offset_minutes' => 60,
                'client_occurred_at' => $grant['server_time'], 'depends_on' => $deps, 'type' => $type, 'payload' => $payload];
            $send = fn ($cmd, $sale = null) => $service->run($context, $proof,
                \App\Modules\Sync\Domain\OperationEnvelope::read(json_encode(['command' => $cmd, 'grant_evidence' => $grant['evidence']]
                    + ($sale ? ['linked_sale' => $sale] : []))), false);
            $buyer = $make(1, 'customer.credit_create', ['display_name' => 'Hauwa']);
            $item = fn ($quantity) => ['public_id' => Uuid::v4(), 'line_number' => 1, 'product_public_id' => $product,
                'quantity' => $quantity, 'observed_price' => '1000.00', 'observed_unit' => 'bag', 'unit_selling_price' => '1000.00'];
            $sale = $make(2, 'sale.complete', ['items' => [$item('7.0000')], 'customer_public_id' => $buyer['resource_id'],
                'cash_amount' => '1000.00', 'transfer_amount' => '1000.00'], [$buyer['operation_id']]);
            $buyer['payload']['linked_sale_operation_id'] = $sale['operation_id'];
            $this->rejects(fn () => $send($buyer), 422);
            self::assertSame('ACCEPTED', $send($buyer, $sale)['state']);
            $changed = $sale;
            $changed['payload']['cash_amount'] = '0.00';
            $this->rejects(fn () => $send($buyer, $changed), 409);
            $posted = $send($sale);
            self::assertSame('ACCEPTED', $posted['state'], $posted['code']);
            self::assertSame($posted, $send($sale));
            self::assertSame($posted['receivable_public_id'], $db->table('receivables')->get()->getRowArray()['public_id']);
            self::assertSame('3500.00', $db->table('sale_items')->get()->getRowArray()['line_cogs_amount']);
            self::assertSame(2, $db->table('sale_payments')->countAllResults());
            $payment = fn ($n, $amount) => $make($n, 'debt.collect', ['customer_public_id' => $buyer['resource_id'],
                'channel' => 'CASH', 'amount' => $amount, 'allocation_mode' => 'OLDEST_FIRST', 'allocations' => [],
                'reviewed_bills' => [['sale_operation_id' => $sale['operation_id'], 'outstanding_amount' => '5000.00',
                    'due_date' => null, 'adjustment_delta' => '0.00', 'collected_amount' => '0.00', 'applied_amount' => $amount]]],
                [$sale['operation_id']]);
            $part = $payment(3, '2000.00');
            self::assertSame('ACCEPTED', $send($part)['state']);
            self::assertSame('ACCEPTED', $send($part)['state']);
            self::assertSame('DEBT_REVIEW_STALE', $send($payment(4, '2000.00'))['code']);
            self::assertSame('DEBT_AMOUNT_EXCEEDS_BALANCE', $send($payment(5, '5000.00'))['code']);
            self::assertSame(1, $db->table('debt_payments')->countAllResults());
            $cash = fn ($n) => $make($n, 'sale.complete', ['items' => [$item('6.0000')], 'cash_amount' => '6000.00', 'transfer_amount' => '0.00']);
            self::assertSame('ACCEPTED', $send($cash(6))['state']);
            self::assertSame('-3.0000', $db->table('stock_positions')->get()->getRowArray()['expected_quantity']);
            // V22 checkpoint before price changes and corrections. Compare each decimal fact exactly.
            $shop = ['tenant_id' => $context->tenantId, 'shop_id' => $context->shopId];
            $facts = fn ($table, $field) => array_column($db->table($table)->where($shop)->orderBy('id')->get()->getResultArray(), $field);
            self::assertSame(['7000.00','6000.00'], $facts('sales', 'total_amount'));
            self::assertSame(['1000.00','1000.00','6000.00'], $facts('sale_payments', 'amount'));
            self::assertSame(['5000.00'], $facts('receivables', 'original_amount'));
            self::assertSame(['2000.00'], $facts('debt_payments', 'amount'));
            self::assertSame(['2000.00'], $facts('debt_payment_allocations', 'amount'));
            self::assertSame(['-7.0000','-6.0000'], $facts('stock_movements', 'quantity_delta'));
            self::assertSame(6, $db->table('sync_receipts')->where($shop)->countAllResults());
            self::assertSame(4, $db->table('sync_receipts')->where($shop + ['state'=>'ACCEPTED'])->countAllResults());
            self::assertSame(6, (int) $db->table('device_sync_cursors')->where($shop)->get()->getRowArray()['last_pushed_client_sequence']);
            self::assertSame(2, $db->table('audit_events')->where($shop + ['action_code'=>'sale.posted'])->countAllResults());
            $db->query("UPDATE products SET current_selling_price='1200.00' WHERE id=2");
            self::assertSame('SALE_PRICE_PERMISSION_REQUIRED', $send($conflict = $cash(7))['code']);
            $db->query("UPDATE products SET status='INACTIVE' WHERE id=2");
            self::assertSame('PRODUCT_INACTIVE', $send($cash(8))['code']);
            self::assertSame(2, $db->table('sales')->countAllResults());
            self::assertSame(2, $db->table('stock_movements')->countAllResults());
            $db->query("UPDATE products SET status='ACTIVE',current_selling_price='1000.00',unit_name='carton' WHERE id=2");
            self::assertSame('PRODUCT_UNIT_CHANGED', $send($cash(9))['code']);
            $db->query("UPDATE products SET unit_name='bag',current_selling_price='1200.00' WHERE id=2");
            $db->query("INSERT INTO membership_permission_grants VALUES (3,1,'sale.price_override',NULL)");
            self::assertSame('SALE_PRICE_PERMISSION_REQUIRED', $send($cash(10))['code']);
            $renewed = $trust->issue($context, $proof, $grant['id']);
            $override = ['provision_version' => $renewed['version'], 'client_occurred_at' => $renewed['server_time']] + $cash(11);
            $msg = \App\Modules\Sync\Domain\OperationEnvelope::read(json_encode(['command' => $override,
                'grant_evidence' => $renewed['evidence']]));
            self::assertSame('ACCEPTED', $service->run($context, $proof, $msg, false)['state']);
            self::assertSame('6000.00', $db->table('sales')->where('public_id', $override['resource_id'])->get()->getRowArray()['total_amount']);

            foreach ([12 => '', 14 => 'Sani'] as $seq => $name) {
                $customer = $make($seq, 'customer.credit_create', ['display_name' => $name]);
                $credit = $make($seq + 1, 'sale.complete', ['items' => [$item('5.0000')],
                    'customer_public_id' => $customer['resource_id'], 'cash_amount' => '0.00', 'transfer_amount' => '0.00'],
                    [$customer['operation_id']]);
                $customer['payload']['linked_sale_operation_id'] = $credit['operation_id'];
                self::assertSame($name ? 'ACCEPTED' : 'REJECTED', $send($customer, $credit)['state']);
                self::assertSame($name ? 'SALE_PRICE_PERMISSION_REQUIRED' : 'DEPENDENCY_FAILED', $send($credit)['code']);
            }
            self::assertSame(2, $db->table('customers')->countAllResults());
            self::assertSame(3, $db->table('sales')->countAllResults());
            self::assertSame(1, $db->table('receivables')->countAllResults());
            self::assertSame(5, $db->table('sync_changes')->where('caused_by_operation_id', $sale['operation_id'])->countAllResults());
            self::assertSame(1, $db->table('audit_events')->where(['action_code' => 'sale.posted',
                'resource_public_id' => $sale['resource_id']])->countAllResults());
            $db->query("UPDATE products SET current_selling_price='1000.00' WHERE id=2");
            $last = $make(16, 'sale.complete', ['items' => [$item('5.0000')], 'customer_public_id' => $customer['resource_id'],
                'cash_amount' => '0.00', 'transfer_amount' => '0.00']);
            $bill = $send($last)['receivable_public_id'];
            foreach ([17, 18] as $n) {
                $collection = $payment($n, '5000.00');
                $collection['depends_on'] = [];
                $collection['payload']['customer_public_id'] = $customer['resource_id'];
                unset($collection['payload']['reviewed_bills'][0]['sale_operation_id']);
                $collection['payload']['reviewed_bills'][0]['receivable_public_id'] = $bill;
                if ($n === 17) $paid = $collection['resource_id'];
                self::assertSame($n === 17 ? 'POSTED' : 'DEBT_AMOUNT_EXCEEDS_BALANCE', $send($collection)['code']);
            }
            self::assertSame(2, $db->table('debt_payment_allocations')->countAllResults());
            $reviews = new \App\Modules\Sync\Application\ExceptionReview($db, new CommercialAccess($db,$audit), $audit,$changes,$request);
            $this->rejects(fn () => $reviews->queue($context, 1), 403);
            $this->rejects(fn () => $reviews->decide($context, ['id'=>$conflict['operation_id'],'decision'=>'CORRECT','reason'=>'Test']), 403);
            $owner = new ShopContext(1,2,6,7,'PRIMARY_OWNER');
            $db->query("INSERT INTO tenant_memberships VALUES (6,1,7,'PRIMARY_OWNER','ACTIVE')");
            $db->query('INSERT INTO users VALUES (7,1,NULL)');
            $db->query("UPDATE products SET current_selling_price='1200.00' WHERE id=2");
            $queue = fn () => array_column($reviews->queue($owner, 1)['items'], null, 'id');
            $price = $queue()[$conflict['operation_id']];
            self::assertSame('1000.00', $price['lines'][0]['price']);
            self::assertSame('1200.00', $price['lines'][0]['current']);
            $correct = ['id'=>$price['id'],'decision'=>'CORRECT','reason'=>'Checked original price','review'=>$price['review']];
            $db->query("UPDATE products SET current_selling_price='1300.00' WHERE id=2");
            $this->rejects(fn () => $reviews->decide($owner,$correct),409);
            $correct['review'] = $queue()[$price['id']]['review'];
            self::assertSame('5000.00', $queue()[$credit['operation_id']]['credit']);
            self::assertStringContainsString('Sani', $queue()[$collection['operation_id']]['customer']);
            $db->query("CREATE TRIGGER interrupt BEFORE INSERT ON audit_events BEGIN SELECT RAISE(ABORT,'review failure'); END");
            try {
                $reviews->decide($owner,$correct);
                self::fail('Expected review failure');
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException|\SQLite3Exception $error) {
                self::assertStringContainsString('review failure', $error->getMessage());
            }
            $db->resetTransStatus();
            $db->query('DROP TRIGGER interrupt');
            self::assertSame(0, $db->table('sync_resolutions')->countAllResults());
            $resolved = $reviews->decide($owner,$correct);
            self::assertSame($resolved, $reviews->decide($owner,$correct));
            self::assertSame($conflict['resource_id'], $resolved['result_id']);
            self::assertSame(1, $db->table('sales')->where('public_id',$resolved['result_id'])->countAllResults());
            self::assertSame('NEEDS_ATTENTION',$send($conflict)['state']);
            self::assertSame(1,$db->table('audit_events')->where('action_code','sync.resolved')->countAllResults());
            $match = ['id'=>$collection['operation_id'],'decision'=>'MATCH','reason'=>'Same receipt checked','target'=>$paid];
            $this->rejects(fn () => $reviews->decide($owner,['target'=>$part['resource_id']] + $match),409);
            $this->rejects(fn () => $reviews->decide($owner,['target'=>Uuid::v4()] + $match),409);
            self::assertSame($paid,$reviews->decide($owner,$match)['result_id']);
            self::assertSame(2,$db->table('debt_payments')->countAllResults());
            self::assertArrayNotHasKey($collection['operation_id'],$queue());
            $this->rejects(fn () => $reviews->decide($owner,['decision'=>'DISMISS'] + $match),409);
            $dismiss = ['id'=>$queue()[array_key_first($queue())]['id'],'decision'=>'DISMISS','reason'=>'Cancelled after checking'];
            $this->rejects(fn () => $reviews->decide($owner,['reason'=>' '] + $dismiss),422);
            $reviews->decide($owner,$dismiss);
            self::assertSame(3,$db->table('sync_resolutions')->countAllResults());
            $report = ['provision_id'=>$renewed['id'],'marker'=>$renewed['marker'],'generation'=>$generation,'pending'=>2,
                'ids'=>[$price['id'],$collection['operation_id']]];
            $this->rejects(fn () => $reviews->report($context,null,$report),409);
            $result = $reviews->report($context,$proof,$report);
            self::assertCount(2,$result['resolved']);
            $devices = new \App\Modules\Device\Infrastructure\DeviceQuery($db);
            $health = $devices->scopedPage(1,2,1)['devices'][0]['progress'];
            self::assertSame(2,$health['pending']);
            self::assertArrayNotHasKey('open',$health);
            self::assertTrue($health['awaiting_ack']);
            self::assertGreaterThan(0,$devices->history($owner,1,20)['devices'][0]['progress']['open']);
        } finally {
            $config->key = $original;
        }
    }

    public function testPhysicalCountAndCutoff(): void
    {
        [$db,$staff,$cookie,$trust,,$audit,$changes] = $this->exchangeFixture();
        $access = new CommercialAccess($db,$audit);
        $owner = new ShopContext(1,2,6,7,'PRIMARY_OWNER');
        $db->query("INSERT INTO tenant_memberships VALUES (6,1,7,'PRIMARY_OWNER','ACTIVE')");
        $db->query('INSERT INTO users VALUES (7,1,NULL)');
        $db->query('ALTER TABLE users ADD COLUMN username');
        $db->query("UPDATE registered_devices SET display_name='Phone'");
        $db->query("INSERT INTO registered_devices (tenant_id,shop_id,public_id,status,display_name) VALUES
            (1,2,?,'ACTIVE','Away'),(3,4,?,'ACTIVE','Foreign')",[$away=Uuid::v4(),Uuid::v4()]);
        $db->query('ALTER TABLE shops ADD COLUMN created_at');
        $db->query("UPDATE shops SET created_at='2025-01-01 00:00:00.000000'");
        $db->query('CREATE TABLE sync_resolutions (operation_id)');
        foreach (['reported_pending','reported_at','count_paused_at','count_position','count_sequence','count_version INTEGER DEFAULT 0'] as $column) {
            $db->query("ALTER TABLE device_sync_cursors ADD COLUMN $column");
        }
        $db->query('DROP TABLE reconciliation_sessions');
        foreach ([
            'reconciliation_sessions'=>'public_id,scope,control_kind,status,cash_period_starts_at,stock_period_starts_at,
                cutoff_at,cutoff_change_sequence,sync_generation_id,previous_cash_session_id,previous_stock_session_id,
                started_by_user_id,started_at,created_at,updated_at,counts_committed_by_user_id,counts_committed_at,
                finalized_by_user_id,finalized_at,aborted_by_user_id,aborted_at,abort_reason',
            'reconciliation_staff_contexts'=>'reconciliation_session_id,membership_id,context_role,user_id,context_starts_at,context_ends_at,notes,created_at',
            'reconciliation_stock_counts'=>'reconciliation_session_id,product_id,expected_quantity,expected_average_unit_cost,
                actual_quantity,variance_quantity,counted_by_user_id,counted_at,explanation,committed_at,created_at,updated_at',
            'reconciliation_device_acknowledgements'=>'reconciliation_session_id,registered_device_id,readiness_status,
                acknowledged_change_sequence,decided_by_user_id,decided_at,created_at,reason',
            'reconciliation_variances'=>'public_id','reconciliation_variance_notes'=>'public_id',
            'stock_movements'=>'public_id,occurred_at,posted_at',
        ] as $table=>$columns) $db->query("CREATE TABLE $table (id INTEGER PRIMARY KEY,tenant_id,shop_id,$columns)");
        foreach (['average_unit_cost','version','cost_basis_state'] as $column) $db->query("ALTER TABLE stock_positions ADD COLUMN $column");
        $db->query("UPDATE products SET unit_name='bag',public_id=? WHERE id=2",[$product=Uuid::v4()]);
        $db->query("INSERT INTO stock_positions VALUES (1,2,2,'37.0000','838.000000',1,'VALID')");
        $db->query("UPDATE device_sync_cursors SET tenant_id=1,shop_id=2,last_delivered_sequence=0,last_acknowledged_at='now',reported_pending=0");
        $config = config('Encryption');
        $previous = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($owner,$cookie,null);
            // SQLite text literals cannot carry the embedded zero in this binary owner snapshot.
            $digest = hash('sha256',json_encode($grant['rights'],JSON_THROW_ON_ERROR));
            $db->query("UPDATE offline_user_provisions SET permissions_snapshot_hash=X'$digest'");
            $identity = ['provision_id'=>$grant['id'],'marker'=>$grant['marker']];
            $service = new \App\Modules\Reconciliation\Application\ControlService($db,$access,$audit,$changes,$config->key,'STOCK');
            $gate = new \App\Modules\Reconciliation\Application\CountReadiness($db,$changes);
            $proof = new \App\Modules\Reconciliation\Application\ReadinessProof($config->key);
            $plan = fn ($id) => $access->mutate($owner,[],fn () => $gate->plan($owner,'STOCK',$id,$proof));
            $transition = fn ($input) => $access->mutate($owner,[],fn () => $gate->transition($owner,$trust,$cookie,$input+$identity));
            $probe = fn () => $transition(['action'=>'probe']);
            $pause = ['action'=>'pause','pending'=>0,'cursor'=>'0','sequence'=>'0'] + $probe();
            $id = Uuid::v4();
            self::assertCount(2,$plan($id)['devices']);
            $this->rejects(fn () => $transition(['pending'=>1]+$pause),409);
            $this->rejects(fn () => $transition(['sequence'=>'1']+$pause),409);
            $transition($pause);
            $this->rejects(fn () => $transition($pause),409);
            $problems = fn () => array_column($plan($id)['devices'],'problem','id');
            self::assertNull($problems()[$this->device]);
            self::assertNotNull($problems()[$away]);
            $start = ['public_id'=>$id,'proof'=>$plan($id)['proof'],'exclude'=>[$away=>'Phone not available']];
            $staffPlan = $access->mutate($staff,[],fn () => $gate->plan($staff,'STOCK',$id,$proof));
            $this->rejects(fn () => $access->mutate($staff,[],fn () =>
                $gate->verify($staff,'STOCK',$id,$proof,['proof'=>$staffPlan['proof']]+$start,$access)),403);
            $this->rejects(fn () => $service->start($owner,['exclude'=>[]]+$start),409);
            $this->rejects(fn () => $service->start($owner,['exclude'=>[$away=>' ']]+$start),422);
            $db->query("UPDATE device_sync_cursors SET count_paused_at='2000-01-01'");
            self::assertNotNull($problems()[$this->device]);
            $this->rejects(fn () => $service->start($owner,$start),409);
            $transition($probe()+$pause);
            $db->query("INSERT INTO sync_changes (sync_generation_id,tenant_id,shop_id) VALUES (1,1,2)");
            $this->rejects(fn () => $service->start($owner,$start),409);
            self::assertSame(0,$db->table('reconciliation_sessions')->countAllResults());
            $db->query('UPDATE device_sync_cursors SET last_delivered_sequence=1,last_acknowledged_sequence=1');
            $transition(['cursor'=>'1']+$probe()+$pause);
            $start['proof'] = $plan($id)['proof'];
            self::assertSame($id,$service->start($owner,$start));
            self::assertSame(1,$db->table('audit_events')->where('action_code','reconciliation.device_excluded')->countAllResults());
            $this->rejects(fn () => $transition(['action'=>'release']+$probe()),409);
            $control = $db->table('reconciliation_sessions')->get()->getRowArray();
            $challenge = $proof->encode(['control_public_id'=>$id,'device_public_id'=>$this->device,'user_id'=>7,
                'membership_id'=>6,'generation_uuid'=>$probe()['generation'],'cutoff_at'=>$control['cutoff_at'],'sequence'=>'1']);
            $request = $identity + ['scope'=>'STOCK','id'=>$id];
            $sheet = fn () => $service->sheet($owner,$cookie,$request,false);
            $this->rejects($sheet,409);
            $service->acknowledge($owner,$id,['proof'=>$challenge],$cookie);
            $first = $sheet();
            self::assertSame(['id','name','unit'],array_keys($first['items'][0]));
            self::assertStringNotContainsString('37.0000',json_encode($first));
            $upload = fn ($revision,$values) => $service->sheet($owner,$cookie,$request+compact('revision','values'),true);
            $this->rejects(fn () => $upload($first['revision'],[$product=>'19',Uuid::v4()=>'20']),422);
            $row = fn () => $db->table('reconciliation_stock_counts')->get()->getRowArray();
            self::assertNull($row()['actual_quantity']);
            $service->count($owner,$id,['product_public_id'=>$product,'actual_quantity'=>'36','expected_updated_at'=>$row()['updated_at']]);
            $this->rejects(fn () => $upload($first['revision'],[$product=>'37']),409);
            $copy = $sheet();
            $upload($copy['revision'],[$product=>'37']);
            self::assertSame('37.0000',$row()['actual_quantity']);
            $this->rejects(fn () => $upload($copy['revision'],[$product=>'38']),409);
            $evidence = new \App\Modules\Reconciliation\Infrastructure\StockCountEvidence($db);
            $service->commit($owner,$id,['expected_commit_revision'=>$evidence->commitRevision($owner,$control+['generation_uuid'=>$probe()['generation']],null)]);
            $service->review($owner,$id);
            $service->finalize($owner,$id);
            $this->rejects(fn () => $upload($copy['revision'],[$product=>'40']),409);
            $frozen = $row();
            $db->query("INSERT INTO stock_movements (public_id,tenant_id,shop_id,occurred_at,posted_at)
                VALUES (?,1,2,'2025-01-02','2099-01-01')",[$source=Uuid::v4()]);
            $command = new \App\Modules\Sync\Domain\ChangeCommand(1,2,'stock_movement',$source);
            $access->mutate($owner,[],fn () => $changes->publish([$command]));
            self::assertSame(1,$db->table('audit_events')->where('action_code','reconciliation.late_operation_associated')->countAllResults());
            self::assertSame($frozen,$row());
            $transition(['action'=>'release']+$probe());
            $other = Uuid::v4();
            $service->start($owner,['public_id'=>$other,'proof'=>$plan($other)['proof'],
                'exclude'=>[$away=>'Away',$this->device=>'No access now']]);
            $service->abort($owner,$other,['reason'=>'Shop closing']);
            $this->rejects(fn () => $service->sheet($owner,$cookie,['id'=>$other]+$request,false),409);
        } finally {
            $config->key = $previous;
            \Config\Services::resetSingle('encrypter');
        }
    }

    public function testRestoreEvidence(): void
    {
        [$db, $context, $proof, $trust, $service, $audit, $changes] = $this->exchangeFixture();
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($context, $proof, null);
            $generation = $db->table('sync_generations')->get()->getRowArray()['generation_uuid'];
            $make = fn ($n) => ['protocol' => 1, 'version' => 1, 'operation_id' => Uuid::v4(), 'resource_id' => Uuid::v4(),
                'device_id' => $this->device, 'provision_id' => $grant['id'], 'provision_version' => '1',
                'generation' => $generation, 'client_sequence' => (string) $n, 'device_local_offset_minutes' => 60,
                'client_occurred_at' => $grant['server_time'], 'depends_on' => [], 'type' => 'money.expense',
                'payload' => ['description' => 'Delivery', 'channel' => 'TRANSFER', 'amount' => '12.50']];
            $raw = fn ($command) => json_encode(['command' => $command, 'grant_evidence' => $grant['evidence']]);
            $parse = fn ($json) => \App\Modules\Sync\Domain\OperationEnvelope::read($json);
            $send = fn ($cmd, $lookup = false) => $service->run($context, $proof, $parse($raw($cmd)), $lookup);
            $one = $make(1);
            self::assertSame('ACCEPTED', $send($one)['state']);
            $check = new \App\Modules\Sync\Application\RecoveryCheck($db, $trust, $changes);
            $item = (object) ['id' => $one['operation_id'], 'hash' => bin2hex($parse($raw($one))->hash)];
            $scope = ['provision_id' => $grant['id'], 'marker' => $grant['marker']];
            $compare = fn () => $check->run($context, $proof, $scope + ['records' => [$item]]);
            self::assertSame('ACCEPTED', $compare()['results'][0]['state']);
            $this->rejects(fn () => $check->run($context, $proof, ['marker'=>'other'] + $scope), 409);
            $this->rejects(fn () => $check->run($context, $proof, $scope + ['records'=>array_fill(0,51,$item)]), 422);
            $next = Uuid::v4();
            $db->query("UPDATE sync_generations SET status='RETIRED'");
            $db->query("INSERT INTO sync_generations VALUES (2,?,'ACTIVE','start')", [$next]);
            $match = $compare();
            self::assertSame($next, $match['generation']);
            self::assertTrue($match['continuous']);
            self::assertSame('1', $match['last']);
            self::assertSame('ACCEPTED', $match['results'][0]['state']);
            $download = new \App\Modules\Sync\Application\ShopDownload($db, new CommercialAccess($db, $audit), $trust, $changes);
            $page = $download->run($context, $proof, 'bootstrap', $scope + ['token' => null]);
            for ($i = 0; !$page['complete'] && $i < 10; $i++) {
                $page = $download->run($context, $proof, 'pull', $scope + ['token' => $page['token']]);
            }
            self::assertTrue($page['complete']);
            self::assertSame('1', $page['lastSequence']);
            self::assertSame(1, (int) $db->table('device_sync_cursors')->where('sync_generation_id', 2)
                ->get()->getRowArray()['last_pushed_client_sequence']);
            $item->hash = str_repeat('0', 64);
            self::assertSame('REVIEW', $compare()['results'][0]['state']);
            $item->hash = bin2hex($parse($raw($one))->hash);
            $db->query("UPDATE subscriptions SET ends_at='2001-01-01'");
            self::assertSame('1', $check->run($context, $proof, $scope)['last']);
            $this->rejects($compare, 403);
            $db->query("UPDATE subscriptions SET ends_at='2099-01-01'");
            $db->query("UPDATE offline_user_provisions SET offline_authorized_until='2001-01-01'");
            self::assertSame('1', $check->run($context, $proof, $scope)['last']);
            $this->rejects($compare, 409);
            $this->rejects(fn () => $download->run($context, $proof, 'bootstrap', $scope + ['token'=>null]), 409);
            $this->rejects(fn () => $check->run($context, null, $scope), 409);
            $db->query("UPDATE offline_user_provisions SET status='REVOKED'");
            $this->rejects(fn () => $check->run($context, $proof, $scope), 409);
            $db->query("UPDATE offline_user_provisions SET status='ACTIVE',offline_authorized_until='2099-01-01'");
            $db->query('UPDATE sync_receipts SET actor_user_id=999');
            self::assertSame('REVIEW', $compare()['results'][0]['state']);
            $db->query('UPDATE sync_receipts SET actor_user_id=?', [$context->userId]);
            $db->query('UPDATE financial_movements SET shop_id=999');
            self::assertSame('REVIEW', $compare()['results'][0]['state']);
            $db->query('UPDATE financial_movements SET shop_id=?', [$context->shopId]);
            $db->query('UPDATE sync_receipts SET client_sequence=2');
            self::assertFalse($compare()['continuous']);
            $db->query('DELETE FROM sync_receipts');
            self::assertFalse($compare()['continuous']);
            self::assertSame('REVIEW', $compare()['results'][0]['state']);
            self::assertSame(1, $db->table('financial_movements')->countAllResults());
            self::assertSame(0, $db->table('sync_receipts')->countAllResults());
        } finally {
            $config->key = $original;
            \Config\Services::resetSingle('encrypter');
        }
    }

    public function testExpenseExchange(): void
    {
        [$db, $context, $proof, $trust, $service] = $this->exchangeFixture();
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($context, $proof, null);
            $generation = $db->table('sync_generations')->get()->getRowArray()['generation_uuid'];
            $make = fn ($n) => ['protocol' => 1, 'version' => 1, 'operation_id' => Uuid::v4(), 'resource_id' => Uuid::v4(),
                'device_id' => $this->device, 'provision_id' => $grant['id'], 'provision_version' => '1',
                'generation' => $generation, 'client_sequence' => (string) $n, 'device_local_offset_minutes' => 60,
                'client_occurred_at' => $grant['server_time'], 'depends_on' => [], 'type' => 'money.expense',
                'payload' => ['description' => 'Delivery', 'channel' => 'TRANSFER', 'amount' => '12.50']];
            $raw = fn ($command) => json_encode(['command' => $command, 'grant_evidence' => $grant['evidence']]);
            $parse = fn ($json) => \App\Modules\Sync\Domain\OperationEnvelope::read($json);
            $send = fn ($cmd, $lookup = false) => $service->run($context, $proof, $parse($raw($cmd)), $lookup);
            $one = $make(1);
            $this->rejects(fn () => $send(['version' => 2] + $one), 422);
            $this->rejects(fn () => $send(['generation' => Uuid::v4()] + $one), 409);
            $this->rejects(fn () => $send(['provision_id' => Uuid::v4()] + $one), 409);
            $this->rejects(fn () => $send(['extra' => 1] + $one), 422);
            $this->rejects(fn () => $send(['device_id' => Uuid::v4()] + $one), 409);
            $this->rejects(fn () => $parse(str_replace('12.50', '12.5', $raw($one))), 422);
            $this->rejects(fn () => $parse(str_replace('"amount":', '"amount":"1.00","\u0061mount":', $raw($one))), 422);
            $this->rejects(fn () => $parse(str_replace('"version":1', '"version":1,"version":1', $raw($one))), 422);
            $this->rejects(fn () => $send($make(2)), 409);
            $this->rejects(fn () => $send(['depends_on' => [Uuid::v4()]] + $one), 409);
            self::assertSame('UNKNOWN', $send($one, true)['state']);
            foreach (['INSERT ON sync_receipts', 'INSERT ON financial_movements', 'INSERT ON audit_events',
                'INSERT ON sync_changes', 'UPDATE ON sync_receipts', 'UPDATE ON device_sync_cursors'] as $stage) {
                $db->query("CREATE TRIGGER interrupt BEFORE $stage BEGIN SELECT RAISE(ABORT,'stage failure'); END");
                try {
                    $send($one);
                    self::fail('Expected transaction failure');
                } catch (\CodeIgniter\Database\Exceptions\DatabaseException|\SQLite3Exception $error) {
                    self::assertStringContainsString('stage failure', $error->getMessage());
                }
                $db->resetTransStatus();
                $db->query('DROP TRIGGER interrupt');
                foreach (['sync_receipts','financial_movements','sync_changes'] as $table) {
                    self::assertSame(0, $db->table($table)->countAllResults());
                }
                self::assertSame(0, $db->table('audit_events')->where('sync_operation_id', $one['operation_id'])->countAllResults());
            }
            $accepted = $send($one);
            self::assertSame('ACCEPTED', $accepted['state']);
            self::assertSame($accepted, $send(array_reverse($one, true)));
            self::assertSame($accepted, $send($one, true));
            self::assertSame('-12.50', $db->table('financial_movements')->get()->getRowArray()['amount_delta']);
            self::assertSame($one['operation_id'], $db->table('sync_changes')->get()->getRowArray()['caused_by_operation_id']);
            $db->query("UPDATE membership_permission_grants SET revoked_at='now' WHERE permission_code='financial.record'");
            $this->rejects(fn () => $send($one, true), 403);
            $db->query('UPDATE membership_permission_grants SET revoked_at=NULL');
            $this->rejects(fn () => $send($make(1)), 409);
            $changed = $one;
            $changed['payload']['amount'] = '13.00';
            $this->rejects(fn () => $send($changed), 409);
            self::assertSame(2, $db->table('audit_events')->where('action_code', 'sync.identity_conflict')->countAllResults());
            $bad = $make(2);
            $bad['payload']['amount'] = '0.00';
            self::assertSame('REJECTED', $send($bad)['state']);
            self::assertSame('DEPENDENCY_FAILED', $send(['depends_on' => [$bad['operation_id']]] + $make(3))['code']);
            $trust->issue($context, $proof, $grant['id']);
            self::assertSame($accepted, $send($one));
            $db->query("UPDATE subscriptions SET ends_at='2001-01-01'");
            self::assertSame('TIMING_REVIEW', $send($make(4))['code']);
            self::assertSame($accepted, $send($one));
            self::assertSame(1, $db->table('financial_movements')->countAllResults());
            self::assertSame(4, $db->table('sync_receipts')->countAllResults());
            $db->query("UPDATE subscriptions SET ends_at='2099-01-01'");
            $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN id INTEGER');
            $db->query('ALTER TABLE reconciliation_sessions ADD COLUMN finalized_at');
        $db->query("ALTER TABLE reconciliation_sessions ADD COLUMN cutoff_at");
            $cash = $make(5);
            $cash['payload']['channel'] = 'CASH';
            self::assertSame('OPENING_CASH_REQUIRED', $send($cash)['code']);
            $db->query("INSERT INTO reconciliation_sessions (id,tenant_id,shop_id,scope,status,control_kind)
                VALUES (1,1,2,'CASH','FINALIZED','OPENING'),(2,1,2,'FULL','COUNTING','STANDARD')");
            $cash = $make(6);
            $cash['payload']['channel'] = 'CASH';
            self::assertSame('CASH_CONTROL_ACTIVE', $send($cash)['code']);
            OfflineTrust::invalidate($db, 1, \App\Support\UtcTimestamp::now());
            $trust->issue($context, $proof, $grant['id']);
            $this->rejects(fn () => $send($one, true), 409);
        } finally {
            $config->key = $original;
            \Config\Services::resetSingle('encrypter');
        }
    }

    public function testScopedDownloadCatchUpAndAcknowledgement(): void
    {
        [$db, $context, $proof, $audit, $access, $trust] = $this->scopedDevice();
        $download = new \App\Modules\Sync\Application\ShopDownload($db, $access, $trust, new ChangeSequenceService($db, service('requestContext')));
        $config = config('Encryption');
        $original = $config->key;
        try {
            $config->key = random_bytes(32);
            $grant = $trust->issue($context, $proof, null);
            $args = ['provision_id' => $grant['id'], 'marker' => $grant['marker']];
            $request = fn ($action, $token = null) => $download->run($context, $proof, $action, $args + ['token' => $token]);
            $this->rejects(fn () => $download->run($context, null, 'bootstrap', $args), 409);
            $other = new ShopContext(7, 2, 3, 4, 'STAFF');
            $this->rejects(fn () => $download->run($other, $proof, 'pull', $args), 403);
            $first = $request('bootstrap');
            self::assertCount(50, $first['rows']);
            $this->rejects(fn () => $request('acknowledge', $first['token']), 409);
            $this->rejects(fn () => $request('pull', 'invalid'), 409);
            $db->query("UPDATE products SET status='INACTIVE' WHERE public_id=?", [$first['rows'][0]['id']]);
            $db->query("INSERT INTO sync_changes (sync_generation_id,tenant_id,resource_type) VALUES (1,1,'product')");
            $next = $request('pull', $first['token']);
            self::assertCount(1, $next['rows']);
            self::assertSame($next['rows'], $request('pull', $first['token'])['rows']);
            $customers = $request('pull', $next['token']);
            self::assertArrayNotHasKey('phone', $customers['rows'][0]);
            $bills = $request('pull', $customers['token']);
            self::assertEquals(10, $bills['rows'][0]['amount']);
            $again = $request('pull', $bills['token']);
            self::assertTrue($again['reset']);
            self::assertCount(50, $again['rows']);
            self::assertNotContains($first['rows'][0]['id'], array_column($again['rows'], 'id'));
            self::assertNotContains('Other', array_column($again['rows'], 'name'));
            $done = $request('pull', $again['token']);
            self::assertTrue($done['complete']);
            self::assertSame('Keffi', $done['branding']['name']);
            for ($i = 0; $i < 2; $i++) {
                self::assertSame('1', $request('acknowledge', $done['token'])['acknowledged']);
            }
            $db->query("INSERT INTO sync_changes (sync_generation_id,tenant_id,shop_id,resource_type) VALUES (1,1,99,'product')");
            $filtered = $request('pull', $done['token']);
            self::assertSame('2', $filtered['cursor']);
            self::assertSame([], $filtered['rows']);
            $request('acknowledge', $filtered['token']);
            $request('acknowledge', $done['token']);
            self::assertEquals(2, $db->table('device_sync_cursors')->get()->getRowArray()['last_acknowledged_sequence']);
            for ($i = 0; $i < 51; $i++) {
                $db->query("INSERT INTO sync_changes (sync_generation_id,tenant_id,resource_type) VALUES (1,1,'subscription')");
            }
            $empty = $request('pull', $filtered['token']);
            self::assertFalse($empty['complete']);
            self::assertSame([], $empty['rows']);
            $ahead = $request('pull', $empty['token']);
            self::assertSame('53', $ahead['cursor']);
            $db->query("UPDATE device_sync_cursors SET last_delivered_sequence=2");
            $this->rejects(fn () => $request('acknowledge', $ahead['token']), 409);
            $db->query("INSERT INTO reconciliation_sessions VALUES ('control',1,2,'FULL','STANDARD','COUNTING',4)");
            $this->rejects(fn () => $request('pull', $done['token']), 409);
            self::assertTrue($request('bootstrap')['cash']);
            $db->query('DELETE FROM reconciliation_sessions');
            $db->query('UPDATE sync_generations SET generation_uuid=?', [Uuid::v4()]);
            $this->rejects(fn () => $request('pull', $done['token']), 409);
            $db->query("UPDATE membership_permission_grants SET revoked_at='now'");
            $this->rejects(fn () => $request('bootstrap'), 409);
        } finally {
            $config->key = $original;
            \Config\Services::resetSingle('encrypter');
        }
    }

    public function testProofStopsValidatingAcrossBothShopAddresses(): void
    {
        $db = $this->connection;
        $db->query('CREATE TABLE tenant_memberships (id, tenant_id, user_id, role, status)');
        $db->query("INSERT INTO tenant_memberships VALUES (3,1,4,'STAFF','ACTIVE')");
        $db->query('CREATE TABLE shop_domains (hostname, tenant_id, shop_id, is_active, verification_status)');
        $db->query("INSERT INTO shop_domains VALUES ('platform.example',1,2,1,'VERIFIED'),('custom.example',1,2,1,'VERIFIED')");
        $db->query("INSERT INTO subscription_plans VALUES (5,'Starter')");
        $db->query("INSERT INTO subscriptions (id,tenant_id,subscription_plan_id,starts_at,ends_at,plan_code_snapshot)
            VALUES (1,1,5,'2000-01-01','2099-01-01','STARTER')");
        $secret = str_repeat('x', 43);
        $db->query('UPDATE registered_devices SET credential_hash=?', [hash('sha256', $secret)]);
        $proof = $this->device . '.' . $secret;
        $first = ShopContext::resolve($db, 4, 'platform.example');
        $second = ShopContext::resolve($db, 4, 'custom.example');
        $validated = $this->devices->validateCurrent($first, $proof);
        self::assertSame('ACTIVE', $validated['device']['status']);
        $this->devices->platformRevoke($this->tenant, $this->device, 9,
            $this->input() + ['expected_updated_at' => $validated['device']['updated_at']]);
        foreach ([$first, $second] as $context) {
            $this->rejects(fn () => $this->devices->validateCurrent($context, $proof), 409);
        }
        $this->service->tenant($this->tenant, 'suspend', 9, $this->input());
        foreach ([$first, $second] as $context) {
            self::assertSame('BLOCKED', (new AccessGate($db))->evaluate($context->tenantId, $context->shopId)->mode);
        }
    }

    public function testInventoryPagesAndMissingSetup(): void
    {
        $db = $this->connection;
        for ($i = 0; $i < 20; $i++) {
            $db->query("INSERT INTO registered_devices (tenant_id,shop_id,public_id,status) VALUES (1,2,?,'PENDING')", [Uuid::v4()]);
        }
        $query = new PlatformAccessQuery($db);
        $first = $query->find($this->tenant, []);
        $last = $query->find($this->tenant, ['page' => '2']);
        self::assertCount(20, $first['inventory']['devices']);
        self::assertCount(1, $last['inventory']['devices']);
        self::assertSame($this->device, $last['inventory']['devices'][0]['public_id']);
        self::assertNull($last['check_decisions']);
        $this->rejects(fn () => $query->find($this->tenant, ['page' => '-1']), 422);
        $db->query('DROP TABLE registered_devices');
        $db->resetDataCache(); // Simulate a fresh request after the fixture schema change.
        self::assertNull($query->find($this->tenant, [])['inventory']);
    }

    public function testRollbackOnAuthorityAndPublicationFailure(): void
    {
        $db = $this->connection;
        $this->rejects(fn () => $this->service->tenant($this->tenant, 'close', 88, $this->input()), 422);
        $db->query('DELETE FROM sync_generations');
        $this->rejects(fn () => $this->service->tenant($this->tenant, 'suspend', 9, $this->input()), 503);
        $this->rejects(fn () => $this->devices->platformRevoke($this->tenant, $this->device, 9,
            $this->input() + ['expected_updated_at' => 'first']), 503);
        foreach (['tenants', 'registered_devices'] as $table) {
            self::assertSame('ACTIVE', $db->table($table)->get()->getRowArray()['status']);
        }
        self::assertSame(0, $db->table('audit_events')->countAll());
    }
}
