<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Subscription\Application\SubscriptionQuery;
use App\Modules\Subscription\Application\SubscriptionService;
use App\Support\UtcTimestamp;
use App\Support\Uuid;
use CodeIgniter\Database\SQLite3;
use CodeIgniter\Test\CIUnitTestCase;

// Exercise real writes and rollback. MySQL lock contention requires the separate WP3 run.
foreach (['Builder', 'Result'] as $component) {
    class_alias('CodeIgniter\\Database\\SQLite3\\' . $component, 'Plan' . $component);
}

final class PlanConnection extends SQLite3\Connection
{
    protected function execute(string $sql)
    {
        if (str_starts_with($sql, 'SELECT GET_LOCK(') || str_starts_with($sql, 'SELECT RELEASE_LOCK(')) {
            return parent::execute('SELECT 1 AS acquired');
        }

        return parent::execute(preg_replace('/\s+FOR UPDATE$/', '', $sql));
    }
}

final class SubscriptionOperationsTest extends CIUnitTestCase
{
    private PlanConnection $plansDb;
    private SubscriptionService $service;
    private string $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->plansDb = new PlanConnection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        foreach ([
            'tenants' => 'id, public_id, status',
            'shops' => 'id, tenant_id, status',
            'auth_groups_users' => 'user_id, "group"',
            'tenant_memberships' => 'tenant_id, role, status',
            'subscription_plans' => 'id, code, name, max_active_staff, monthly_price_amount, currency_code, is_active',
            'subscriptions' => 'id INTEGER PRIMARY KEY, tenant_id INTEGER, public_id, subscription_plan_id INTEGER, entitlement_type, starts_at, ends_at, plan_code_snapshot, max_active_staff_snapshot INTEGER, price_amount_snapshot, currency_code, external_reference, reason, created_by_user_id, created_at, supersedes_subscription_id INTEGER',
            'subscription_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id INTEGER, subscription_id INTEGER, previous_subscription_id INTEGER, event_type, effective_at, external_reference, reason, actor_user_id, created_at',
            'audit_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id, shop_id, actor_type, actor_user_id, actor_membership_id, actor_device_id, action_code, category, resource_type, resource_public_id, reason, change_metadata, caused_by_audit_event_id, correlation_id, sync_operation_id, ip_address, user_agent_hash, occurred_at, created_at',
            'sync_generations' => 'id, generation_uuid, status',
            'sync_changes' => 'id INTEGER PRIMARY KEY, sync_generation_id, tenant_id, shop_id, resource_type, resource_public_id, change_kind, changed_at, caused_by_operation_id, correlation_id',
        ] as $table => $columns) {
            $db->query("CREATE TABLE $table ($columns)");
        }
        $this->tenant = Uuid::v4();
        $db->query("INSERT INTO tenants VALUES (1,?,'ACTIVE')", [$this->tenant]);
        $db->query("INSERT INTO shops VALUES (2,1,'ACTIVE')");
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin')");
        $db->query("INSERT INTO sync_generations VALUES (1,?,'ACTIVE')", [Uuid::v4()]);
        $db->query("INSERT INTO subscription_plans VALUES (1,'STARTER','Starter',2,'5000.00','NGN',1),
            (2,'GROWTH','Growth',5,'10000.00','NGN',1),(3,'TRIAL','Trial',5,'0.00','NGN',1)");
        $this->service = new SubscriptionService($db, new AuditService($db, service('requestContext')));
    }

    private function seed(string $code = 'STARTER', string $end = '2090-01-01 12:00:00.123456'): void
    {
        $this->plansDb->query("INSERT INTO subscriptions (public_id,tenant_id,subscription_plan_id,entitlement_type,starts_at,ends_at,plan_code_snapshot,max_active_staff_snapshot)
            SELECT ?,1,id,?,'2001-01-01 00:00:00.000000',?,code,max_active_staff FROM subscription_plans WHERE code=?",
            [Uuid::v4(), $code === 'TRIAL' ? 'TRIAL' : 'PAID', $end, $code]);
    }

    private function review(string $operation, string $plan, string $mode = 'NOW', string $end = '2091-01-01T00:00'): array
    {
        $input = ['operation' => $operation, 'plan_code' => $plan, 'start_mode' => $mode,
            'ends_at' => $end, 'reason' => 'Approved plan change', 'days' => '5'];
        $preview = $this->service->preview($this->tenant, 9, $input);
        return $input + ['review' => $preview['review'], 'confirmed' => true];
    }

    public function testUpgradePreservesPurchasedEndAndReplacesAccessAtExactInstant(): void
    {
        $this->seed();
        $input = $this->review('UPGRADE', 'GROWTH');
        self::assertSame(1, $this->plansDb->table('subscriptions')->countAllResults());
        $receipt = $this->service->create($this->tenant, 9, $input);
        $gate = new AccessGate($this->plansDb);
        $before = (new DateTimeImmutable($receipt['starts_at']))->modify('-1 microsecond')->format('Y-m-d H:i:s.u');
        self::assertSame('STARTER', $gate->evaluate(1, 2, $before)->planCode);
        self::assertSame('GROWTH', $gate->evaluate(1, 2, $receipt['starts_at'])->planCode);
        self::assertSame('READ_ONLY', $gate->evaluate(1, 2, $receipt['ends_at'])->mode);
        $page = $this->service->state($this->tenant, ['limit' => 1]);
        self::assertArrayNotHasKey('id', $page['current']);
        $history = $this->service->state($this->tenant, ['cursor' => $page['timeline']['next_cursor']]);
        self::assertSame('2090-01-01 12:00:00.123456', $history['timeline']['items'][0]['original_ends_at']);
        self::assertSame('Replaced by upgrade', $history['timeline']['items'][0]['state']);
        self::assertSame(0, $this->service->recordExpiries(9));
        foreach (['subscription_events', 'sync_changes', 'audit_events'] as $table) {
            self::assertSame(1, $this->plansDb->table($table)->countAllResults());
        }
    }

    public function testImmediateUpgradeCanKeepOriginalEndBeforeScheduledRenewal(): void
    {
        $this->seed();
        $this->service->create($this->tenant, 9, $this->review('RENEW', 'STARTER', 'BOUNDARY'));
        $receipt = $this->service->create($this->tenant, 9, $this->review('UPGRADE', 'GROWTH', 'NOW', ''));
        self::assertSame('2090-01-01 12:00:00.123456', $receipt['ends_at']);
        self::assertSame('STARTER', (new AccessGate($this->plansDb))->evaluate(1, 2, $receipt['ends_at'])->planCode);
    }

    public function testLateRenewalPreservesGapAndExpiryIsRepeatSafe(): void
    {
        $this->seed('STARTER', '2020-01-01 00:00:00.000000');
        $this->service->create($this->tenant, 9, $this->review('RENEW', 'STARTER'));
        self::assertSame('READ_ONLY', (new AccessGate($this->plansDb))->evaluate(1, 2, '2021-01-01 00:00:00.000000')->mode);
        self::assertSame(1, $this->service->recordExpiries(9));
        self::assertSame(0, $this->service->recordExpiries(9));
        self::assertSame('FULL', (new AccessGate($this->plansDb))->evaluate(1, 2)->mode);
    }

    public function testScheduledLimitAndStaleConfirmation(): void
    {
        $this->seed('GROWTH');
        $input = $this->review('DOWNGRADE', 'STARTER', 'BOUNDARY');
        $this->plansDb->query("INSERT INTO tenant_memberships VALUES (1,'STAFF','ACTIVE')");
        try {
            $this->service->create($this->tenant, 9, $input);
            self::fail('Stale confirmation succeeded.');
        } catch (ApiException $e) {
            self::assertSame('STALE_REVIEW', $e->errorCode);
        }
        $receipt = $this->service->create($this->tenant, 9, $this->review('DOWNGRADE', 'STARTER', 'BOUNDARY'));
        self::assertSame('2090-01-01 12:00:00.123456', $receipt['starts_at']);
        self::assertSame(2, (new SubscriptionQuery($this->plansDb))->scheduledReduction(1, UtcTimestamp::now(), 5)['staff_limit']);
    }

    public function testTrialExtensionAndRetry(): void
    {
        $this->seed('TRIAL');
        $input = $this->review('EXTEND', 'TRIAL', 'BOUNDARY');
        $receipt = $this->service->create($this->tenant, 9, $input);
        self::assertSame('2090-01-06 12:00:00.123456', $receipt['ends_at']);
        $this->expectException(ApiException::class);
        $this->service->create($this->tenant, 9, $input);
    }

    public function testScheduledCapBlocksStaffActivationWithoutRemovingAnyone(): void
    {
        $this->seed('GROWTH');
        $this->service->create($this->tenant, 9, $this->review('DOWNGRADE', 'STARTER', 'BOUNDARY'));
        $this->plansDb->query("INSERT INTO tenant_memberships VALUES (1,'STAFF','ACTIVE'),(1,'STAFF','ACTIVE')");
        $staff = new \App\Modules\Identity\Application\StaffService(
            $this->plansDb, new AuditService($this->plansDb, service('requestContext')), service('userSessionRevocation'),
        );
        try {
            (new ReflectionMethod($staff, 'assertCapacity'))->invoke($staff, 1);
            self::fail('Scheduled cap ignored.');
        } catch (ApiException $e) {
            self::assertSame('STAFF_CAP_REACHED', $e->errorCode);
        }
        self::assertSame(2, $this->plansDb->table('tenant_memberships')->where('status', 'ACTIVE')->countAllResults());
    }

    public function testRejectsTrialConversionAboveCapAndInvalidDate(): void
    {
        $this->seed('TRIAL');
        $this->plansDb->query("INSERT INTO tenant_memberships VALUES (1,'STAFF','ACTIVE'),(1,'STAFF','ACTIVE'),(1,'STAFF','ACTIVE')");
        foreach (['2091-01-01T00:00' => 'SUBSCRIPTION_STAFF_CAP_CONFLICT', '2091-02-30T00:00' => 'VALIDATION_FAILED'] as $end => $expected) {
            try {
                $this->review('ACTIVATE', 'STARTER', 'BOUNDARY', $end);
                self::fail('Invalid activation accepted.');
            } catch (ApiException $e) {
                self::assertSame($expected, $e->errorCode);
            }
        }
        self::assertSame(1, $this->plansDb->table('subscriptions')->countAllResults());
    }

    public function testRejectsShortenedPaidTimeAndBookedOverlap(): void
    {
        $this->seed();
        $this->service->create($this->tenant, 9, $this->review('RENEW', 'STARTER', 'BOUNDARY'));
        foreach (['2089-12-01T00:00' => 'CONFLICT', '2092-01-01T00:00' => 'SUBSCRIPTION_OVERLAP'] as $end => $expected) {
            try {
                $this->review('UPGRADE', 'GROWTH', 'NOW', $end);
                self::fail('Invalid upgrade accepted.');
            } catch (ApiException $e) {
                self::assertSame($expected, $e->errorCode);
            }
        }
    }

    public function testLifecycleRestrictionsAndUnconfirmedWrite(): void
    {
        $this->seed();
        $gate = new AccessGate($this->plansDb);
        $this->plansDb->query("UPDATE tenants SET status='SUSPENDED'");
        self::assertSame('BLOCKED', $gate->evaluate(1, 2)->mode);
        $request = $this->review('RENEW', 'STARTER', 'BOUNDARY');
        $request['confirmed'] = 'true';
        try {
            $this->service->create($this->tenant, 9, $request);
            self::fail('Non-boolean confirmation accepted.');
        } catch (ApiException $e) {
            self::assertSame('CONFIRMATION_REQUIRED', $e->errorCode);
        }
        $this->plansDb->query("UPDATE tenants SET status='CLOSED'");
        self::assertSame('CLOSED', $gate->evaluate(1, 2)->mode);
        $this->expectException(ApiException::class);
        $this->review('RENEW', 'STARTER', 'BOUNDARY');
    }

    public function testEventPagesUseTenantScopedCursorAndStableOrder(): void
    {
        $this->seed('STARTER', '2020-01-01 00:00:00.000000');
        $this->service->create($this->tenant, 9, $this->review('RENEW', 'STARTER'));
        $this->service->recordExpiries(9);
        $first = $this->service->state($this->tenant, ['view' => 'events', 'limit' => '1'])['timeline'];
        self::assertSame('RENEWED', $first['items'][0]['event_type']);
        $next = $this->service->state($this->tenant, ['view' => 'events', 'cursor' => $first['next_cursor']])['timeline'];
        self::assertSame('EXPIRED', $next['items'][0]['event_type']);
        self::assertNull($next['next_cursor']);
        $this->expectException(ApiException::class);
        $this->service->state($this->tenant, ['view' => 'events', 'cursor' => Uuid::v4()]);
    }

    public function testInactivePlanAndPriceChangeInvalidateReview(): void
    {
        $input = $this->review('ACTIVATE', 'GROWTH');
        $this->plansDb->query("UPDATE subscription_plans SET monthly_price_amount='15000.00' WHERE code='GROWTH'");
        try {
            $this->service->create($this->tenant, 9, $input);
            self::fail('Price changed after review.');
        } catch (ApiException $e) {
            self::assertSame('STALE_REVIEW', $e->errorCode);
        }
        $this->plansDb->query("UPDATE subscription_plans SET is_active=0 WHERE code='GROWTH'");
        $this->expectException(ApiException::class);
        $this->review('ACTIVATE', 'GROWTH');
    }

    public function testRollbackWhenPublicationFails(): void
    {
        $input = $this->review('ACTIVATE', 'STARTER');
        $this->plansDb->query('DELETE FROM sync_generations');
        try {
            $this->service->create($this->tenant, 9, $input);
            self::fail('Missing generation accepted.');
        } catch (ApiException $e) {
            self::assertSame('SYNC_GENERATION_UNAVAILABLE', $e->errorCode);
        }
        foreach (['subscriptions', 'subscription_events', 'audit_events'] as $table) {
            self::assertSame(0, $this->plansDb->table($table)->countAllResults());
        }
    }
}
