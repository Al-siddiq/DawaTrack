<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Support\Uuid;
use CodeIgniter\Database\SQLite3;
use CodeIgniter\Test\CIUnitTestCase;

// SQLite exercises writes and rollback only. MySQL lock behaviour needs a separate run.
foreach (['Builder', 'Result'] as $component) {
    class_alias('CodeIgniter\\Database\\SQLite3\\' . $component, 'DomainOps' . $component);
}

final class DomainOpsConnection extends SQLite3\Connection
{
    protected function execute(string $sql)
    {
        return parent::execute(preg_replace('/\s+FOR UPDATE$/', '', $sql));
    }
}

use App\Modules\BrandingDomain\Application\DomainQuery;
use App\Modules\BrandingDomain\Application\DomainService;

final class DomainOperationsTest extends CIUnitTestCase
{
    private DomainOpsConnection $connection;
    private DomainQuery $query;
    private DomainService $service;
    private string $custom;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->connection = new DomainOpsConnection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        foreach ([
            'audit_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id, shop_id, actor_type, actor_user_id, actor_membership_id, actor_device_id, action_code, category, resource_type, resource_public_id, reason, change_metadata, caused_by_audit_event_id, correlation_id, sync_operation_id, ip_address, user_agent_hash, occurred_at, created_at',
            'auth_groups_users' => 'user_id, "group"',
            'tenants' => 'id,public_id,legal_or_business_name',
            'shops' => 'id,tenant_id,public_id,name',
            'shop_domains' => 'id INTEGER PRIMARY KEY,tenant_id,shop_id,public_id,hostname,domain_type,verification_status,
                certificate_status,is_active,is_primary,verification_method,verification_reference,verified_at,activated_at,
                deactivated_at,updated_by_user_id,created_at,updated_at,verification_token_hash',
            'sync_generations' => 'id,generation_uuid,status',
            'sync_changes' => 'id INTEGER PRIMARY KEY,sync_generation_id,tenant_id,shop_id,resource_type,resource_public_id,
                change_kind,changed_at,caused_by_operation_id,correlation_id',
        ] as $table => $fields) {
            $db->query("CREATE TABLE $table ($fields)");
        }
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin')");
        $db->query("INSERT INTO sync_generations VALUES (1,?,'ACTIVE')", [Uuid::v4()]);
        $db->query("INSERT INTO tenants VALUES (1,?,'Business')", [Uuid::v4()]);
        $db->query("INSERT INTO shops VALUES (2,1,?,'Shop')", [Uuid::v4()]);
        $this->custom = Uuid::v4();
        foreach (['PLATFORM_SUBDOMAIN', 'CUSTOM'] as $index => $type) {
            $db->query("INSERT INTO shop_domains (tenant_id,shop_id,public_id,hostname,domain_type,verification_status,
                certificate_status,is_active,is_primary) VALUES (1,2,?,?,?,'VERIFIED','ACTIVE',1,?)",
                [$index ? $this->custom : Uuid::v4(), $index ? 'custom.example' : 'platform.example', $type, $index]);
        }
        $this->query = new DomainQuery($db);
        $this->service = new DomainService($db, new AuditService($db, service('requestContext')));
    }

    private function failure(): array
    {
        $row = $this->query->inventory(['domain_type' => 'CUSTOM', 'q' => 'Business'])['items'][0];
        return ['confirmed' => true, 'reason' => 'Certificate failed', 'ready' => false, 'review' => $row['review']];
    }

    public function testPrimaryFailureRestoresPlatformAndRejectsReplay(): void
    {
        $input = $this->failure();
        $this->service->transition($this->custom, 9, 'tls', $input);
        $rows = $this->query->ownerList(1, 2);
        self::assertSame('platform.example', $rows[0]['hostname']);
        self::assertTrue($rows[0]['is_primary']);
        self::assertFalse($rows[1]['is_active']);
        self::assertSame('FAILED', $rows[1]['certificate_status']);
        foreach (['audit_events','sync_changes'] as $table) {
            self::assertSame(2, $this->connection->table($table)->countAll());
        }
        $this->expectException(DomainException::class);
        $this->service->transition($this->custom, 9, 'tls', $input);
    }

    public function testSecondaryFailure(): void
    {
        $this->connection->query('UPDATE shop_domains SET is_primary=1-is_primary');
        $this->service->transition($this->custom, 9, 'tls', $this->failure());
        self::assertSame(1, $this->connection->table('sync_changes')->countAll());
        self::assertSame(1, $this->query->inventory(['is_active' => '1'])['total']);
    }

    public function testRejectsStringReadiness(): void
    {
        $this->expectException(ApiException::class);
        $this->service->transition($this->custom, 9, 'tls', ['ready' => 'false'] + $this->failure());
    }

    public function testUnhealthyFallback(): void
    {
        $this->connection->query('UPDATE shop_domains SET is_active=0 WHERE id=1');
        $this->expectExceptionMessage('No healthy platform');
        $this->service->transition($this->custom, 9, 'tls', $this->failure());
    }

    public function testRollbackOnMissingGeneration(): void
    {
        $this->connection->query('DELETE FROM sync_generations');
        try {
            $this->service->transition($this->custom, 9, 'tls', $this->failure());
            self::fail('Expected publication failure');
        } catch (ApiException $error) {
            self::assertSame('SYNC_GENERATION_UNAVAILABLE', $error->errorCode);
        }
        self::assertSame(0, $this->connection->table('audit_events')->countAll());
        self::assertSame('custom.example', $this->query->ownerList(1, 2)[0]['hostname']);
    }

    public function testOnlyPendingChallengesExpireFromIssuanceOrRotation(): void
    {
        $db = $this->connection;
        $db->query("INSERT INTO audit_events (tenant_id,shop_id,resource_type,resource_public_id,action_code,created_at)
            VALUES (1,2,'shop_domain',?,'domain.requested','2026-01-31 15:01:00')", [$this->custom]);
        self::assertSame('2026-02-01 15:01:00.000000', $this->query->deadline(1, 2, $this->custom));
        self::assertArrayNotHasKey('needs_rotation', $this->query->ownerList(1, 2)[0]);
        $db->query("UPDATE shop_domains SET verification_status='PENDING',updated_at=CURRENT_TIMESTAMP WHERE id=2");
        self::assertTrue($this->query->ownerList(1, 2)[0]['needs_rotation']);
        $db->query("INSERT INTO audit_events (tenant_id,shop_id,resource_type,resource_public_id,action_code,created_at)
            VALUES (1,2,'shop_domain',?,'domain.challenge_rotated',CURRENT_TIMESTAMP)", [$this->custom]);
        self::assertFalse($this->query->ownerList(1, 2)[0]['needs_rotation']);
        self::assertSame([], $this->query->ownerList(1, 3));
    }

    public function testAuditFailureRollsBackTheAddress(): void
    {
        $this->connection->query('DELETE FROM auth_groups_users');
        try {
            $this->service->transition($this->custom, 9, 'tls', $this->failure());
            self::fail('Expected Audit failure');
        } catch (ApiException $error) {
            self::assertSame('AUDIT_CONTEXT_INVALID', $error->errorCode);
        }
        self::assertSame('custom.example', $this->query->ownerList(1, 2)[0]['hostname']);
        self::assertSame(0, $this->connection->table('sync_changes')->countAll());
    }

    public function testBrandingPreviewIsScopedAndExcludesStorage(): void
    {
        $db = $this->connection;
        $db->query('CREATE TABLE shop_branding_profiles (tenant_id,shop_id,brand_display_name,tagline,primary_colour,
            secondary_colour,accent_colour,theme_colour,background_colour,pwa_full_name,pwa_short_name,
            application_title,configuration_version,updated_at)');
        $db->query('CREATE TABLE shop_brand_assets (id INTEGER PRIMARY KEY,tenant_id,shop_id,public_id,asset_type,
            mime_type,width_px,height_px,file_size_bytes,is_active,activated_at,deactivated_at,storage_key)');
        $db->query("INSERT INTO shop_brand_assets (tenant_id,shop_id,public_id,storage_key)
            VALUES (1,2,'local','private'),(2,2,'foreign','private'),(1,3,'other','private')");
        $view = $this->query->branding($this->custom);
        self::assertSame(['local'], array_column($view['assets'], 'public_id'));
        self::assertArrayNotHasKey('storage_key', $view['assets'][0]);
    }
}
