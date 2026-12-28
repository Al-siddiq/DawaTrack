<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\{AuditQuery, AuditQueryService, AuditService, SupportAuditAccessService};
use App\Support\Uuid;
use CodeIgniter\Database\SQLite3;
use CodeIgniter\Session\SessionInterface;
use CodeIgniter\Test\CIUnitTestCase;

final class SupportAuditTest extends CIUnitTestCase
{
    private SQLite3\Connection $connection;
    private AuditQueryService $query;
    private SupportAuditAccessService $service;
    private string $tenant;
    private string $shop;
    private string $other;
    private string $related;
    private array $state = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->connection = new SQLite3\Connection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        foreach ([
            'tenants' => 'id,public_id,legal_or_business_name',
            'shops' => 'id,tenant_id,public_id,name',
            'auth_groups_users' => 'user_id,"group"',
            'users' => 'id,username',
            'tenant_memberships' => 'id,tenant_id,role',
            'audit_events' => 'id INTEGER PRIMARY KEY,public_id,tenant_id,shop_id,actor_type,actor_user_id,actor_membership_id,
                actor_device_id,action_code,category,resource_type,resource_public_id,reason,change_metadata,caused_by_audit_event_id,
                correlation_id,sync_operation_id,ip_address,user_agent_hash,occurred_at,created_at',
        ] as $name => $columns) {
            $db->query("CREATE TABLE $name ($columns)");
        }
        $db->query("INSERT INTO users VALUES (9,'operator')");
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin'),(10,'platform_admin')");
        $db->query("INSERT INTO tenants VALUES (1,?,'Business'),(2,?,'Other')", [$this->tenant = Uuid::v4(), Uuid::v4()]);
        $db->query("INSERT INTO shops VALUES (3,1,?,'First'),(4,2,?,'Second')", [$this->shop = Uuid::v4(), $this->other = Uuid::v4()]);
        $this->query = new AuditQueryService($db);
        $this->service = $this->access(time() + 600);
        $this->related = Uuid::v4();
    }

    private function access(int $expiry): SupportAuditAccessService
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('get')->willReturnCallback(fn ($key) => $this->state[$key] ?? null);
        $session->method('set')->willReturnCallback(function ($key, $value) { $this->state[$key] = $value; });
        $session->method('remove')->willReturnCallback(function ($key) { unset($this->state[$key]); });
        return new SupportAuditAccessService($this->connection, new AuditService($this->connection, service('requestContext')), $session, $expiry);
    }

    private function denied(callable $call, int $status): void
    {
        try {
            $call();
            self::fail('Expected denial');
        } catch (ApiException $error) {
            self::assertSame($status, $error->status);
        }
    }

    private function event(?int $tenant, ?int $shop, ?int $cause = null): string
    {
        $id = Uuid::v4();
        $this->connection->table('audit_events')->insert([
            'public_id' => $id, 'tenant_id' => $tenant, 'shop_id' => $shop,
            'actor_type' => 'USER', 'actor_user_id' => 9, 'action_code' => 'sale.posted',
            'category' => 'SALE', 'resource_type' => 'sale', 'resource_public_id' => Uuid::v4(),
            'reason' => 'private note', 'change_metadata' => '{"amount":"123.00","name":"private customer"}',
            'correlation_id' => $this->related, 'caused_by_audit_event_id' => $cause,
            'occurred_at' => '2026-12-22 08:00:00.000000', 'created_at' => '2026-12-22 08:00:00.000000',
        ]);
        return $id;
    }

    public function testContinuationBoundToEventActorSessionAndMfa(): void
    {
        $entry = $this->service->establish(9, $this->tenant, $this->shop, 'Review a missing event');
        $id = $entry['access_id'];
        self::assertLessThanOrEqual(time() + 600, $entry['expires']);
        self::assertSame($this->shop, $this->service->resume(9, $id)['shop_public_id']);
        $this->denied(fn () => $this->service->resume(10, $id), 403);
        $this->denied(fn () => $this->access(time() - 1)->resume(9, $id), 403);
        $state = $this->state;
        $this->state = [];
        $this->denied(fn () => $this->service->resume(9, $id), 403);
        $this->state = $state;
        $this->service->leave(9, $id);
        $this->denied(fn () => $this->service->resume(9, $id), 403);
        self::assertSame(1, $this->connection->table('audit_events')->countAll());
        self::assertSame(0, $this->connection->table('tenant_memberships')->countAll());
    }

    public function testNoContinuationWithoutCommittedEvidence(): void
    {
        $this->denied(fn () => $this->service->establish(9, $this->tenant, $this->other, 'Check'), 404);
        $this->denied(fn () => $this->service->establish(9, $this->tenant, $this->shop, ' '), 422);
        $this->denied(fn () => $this->service->establish(99, $this->tenant, $this->shop, 'Check'), 422);
        self::assertSame([], $this->state);
        self::assertSame(0, $this->connection->table('audit_events')->countAll());
    }

    public function testReplacementAndExpiredEvidence(): void
    {
        $one = $this->service->establish(9, $this->tenant, $this->shop, 'First')['access_id'];
        $two = $this->service->establish(9, $this->tenant, $this->shop, 'Second')['access_id'];
        $this->denied(fn () => $this->service->resume(9, $one), 403);
        $this->service->leave(9, $one);
        self::assertSame($two, $this->service->resume(9, $two)['access_id']);
        $this->connection->query("UPDATE audit_events SET created_at='2001-01-01 00:00:00'");
        $this->denied(fn () => $this->service->resume(9, $two), 403);
    }

    public function testPlatformTenantAndRelatedEvidenceStaySeparate(): void
    {
        $foreign = $this->event(2, 4);
        $platform = $this->event(null, null);
        $tenant = $this->event(1, null);
        $shop = $this->event(1, 3, 1);
        $filters = AuditQuery::from(['actor' => 'operator', 'correlation_id' => $this->related, 'page_size' => 1]);
        $page = $this->query->supportPage(1, 3, $filters);
        self::assertSame($shop, $page->events[0]['public_id']);
        self::assertNotNull($page->nextCursor);
        $next = AuditQuery::from(['cursor' => $page->nextCursor]);
        self::assertSame([$tenant], array_column($this->query->supportPage(1, 3, $next)->events, 'public_id'));
        $this->denied(fn () => $this->query->platformPage($next), 422);
        $this->denied(fn () => $this->query->supportPage(2, 4, $next), 422);
        self::assertSame([$platform], array_column($this->query->platformPage($filters)->events, 'public_id'));
        $this->denied(fn () => $this->query->platformDetail($shop), 404);
        $this->denied(fn () => $this->query->supportDetail(1, 3, $foreign), 404);
        $detail = $this->query->supportDetail(1, 3, $shop);
        self::assertNull($detail['caused_by_public_id']);
        self::assertSame([$tenant], array_column($detail['related_events'], 'public_id'));
        foreach ([$detail, $this->query->platformDetail($platform), $page->events[0]] as $record) {
            self::assertStringNotContainsString('private', json_encode($record));
            self::assertArrayNotHasKey('change_metadata', $record);
            self::assertArrayNotHasKey('reason', $record);
        }
        self::assertSame('private note', $this->query->ownerDetail(1, 3, $shop)['reason']);
        self::assertSame(4, $this->connection->table('audit_events')->countAll());
    }

    public function testBounds(): void
    {
        foreach ([['tenant_id' => '1'], ['cursor' => []], ['page_size' => '10x'], ['page_size' => 51],
            ['actor' => []], ['from' => '2025-01-01', 'to' => '2026-12-22']] as $input) {
            $this->denied(fn () => AuditQuery::from($input), 422);
        }
    }
}
