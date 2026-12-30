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

// The fixture simulates the MySQL metadata check and removes row-lock syntax only.
foreach (['Builder', 'Result'] as $component) {
    class_alias('CodeIgniter\\Database\\SQLite3\\' . $component, 'AccessOps' . $component);
}

final class AccessOpsConnection extends SQLite3\Connection
{
    protected function execute(string $sql)
    {
        if (str_contains($sql, 'information_schema.REFERENTIAL_CONSTRAINTS')) {
            return parent::execute("SELECT 'fk_audit_events_device' AS CONSTRAINT_NAME");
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

    public function testScopedDownloadCatchUpAndAcknowledgement(): void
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
