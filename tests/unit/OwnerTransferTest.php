<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Identity\Application\OwnerLifecycleService;
use App\Support\Uuid;
use CodeIgniter\Database\SQLite3;
use CodeIgniter\Test\CIUnitTestCase;

// SQLite exercises writes and rollback only. MySQL lock behaviour needs a separate run.
foreach (['Builder', 'Result'] as $component) {
    class_alias('CodeIgniter\\Database\\SQLite3\\' . $component, 'Transfer' . $component);
}

final class TransferConnection extends SQLite3\Connection
{
    protected function execute(string $sql)
    {
        if (str_starts_with($sql, 'SELECT GET_LOCK(') || str_starts_with($sql, 'SELECT RELEASE_LOCK(')) {
            return parent::execute('SELECT 1 AS acquired');
        }
        return parent::execute(preg_replace('/\s+FOR UPDATE$/', '', $sql));
    }
}

final class TransferDatabase extends \Config\Database
{
    public static function useConnection(TransferConnection $db): void
    {
        static::$instances['tests'] = $db;
    }
}

final class OwnerTransferTest extends CIUnitTestCase
{
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testRecoveryForcesResetAndReportsFailedRevocationAfterCommit(): void
    {
        $db = new TransferConnection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        TransferDatabase::useConnection($db);
        foreach ([
            'settings' => 'id INTEGER PRIMARY KEY, class, key, value, type, context, created_at, updated_at',
            'users' => 'id INTEGER PRIMARY KEY, username, active, deleted_at',
            'auth_groups_users' => 'user_id, "group"',
            'auth_remember_tokens' => 'user_id',
            'auth_identities' => 'id INTEGER PRIMARY KEY, user_id, type, secret, secret2, force_reset DEFAULT 0, expires, created_at, updated_at',
            'tenant_memberships' => 'id, tenant_id, user_id, public_id, role, status',
            'tenants' => 'id, public_id, status',
            'shops' => 'id, tenant_id',
            'audit_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id, shop_id, actor_type, actor_user_id, actor_membership_id, actor_device_id, action_code, category, resource_type, resource_public_id, reason, change_metadata, caused_by_audit_event_id, correlation_id, sync_operation_id, ip_address, user_agent_hash, occurred_at, created_at',
        ] as $table => $fields) {
            $db->query("CREATE TABLE $table ($fields)");
        }
        $db->query("INSERT INTO users VALUES (5,'owner',1,NULL)");
        $db->query("INSERT INTO tenants VALUES (1,?,'ACTIVE')", [Uuid::v4()]);
        $db->query('INSERT INTO shops VALUES (2,1)');
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin')");
        $db->query("INSERT INTO auth_identities (user_id,type,secret) VALUES (5,'email_password','owner@example.invalid'), (5,'magic-link','old'), (5,'access_token','unused')");
        $db->query('INSERT INTO auth_remember_tokens VALUES (5)');
        $membership = Uuid::v4();
        $db->query("INSERT INTO tenant_memberships VALUES (3,1,5,?,'PRIMARY_OWNER','ACTIVE')", [$membership]);
        $cache = $this->createMock(\CodeIgniter\Cache\CacheInterface::class);
        $cache->expects(self::once())->method('save')->willReturnCallback(static function () use ($db) {
            self::assertSame(0, $db->transDepth);
            return false;
        });
        $revocation = new \App\Security\UserSessionRevocationService($cache, $this->createStub(\CodeIgniter\Session\Session::class));
        $service = new \App\Modules\Identity\Application\OwnerInvitationService($db, new AuditService($db, service('requestContext')), $revocation);
        try {
            $service->issueForMembership($membership, 9, 'Test recovery', true);
            self::fail('Failed revocation was not reported.');
        } catch (ApiException $e) {
            self::assertSame('OWNER_SESSION_REVOCATION_FAILED', $e->errorCode);
        }
        self::assertSame(1, (int) $db->table('auth_identities')->where('type', 'email_password')->get()->getRow()->force_reset);
        self::assertSame(0, $db->table('auth_remember_tokens')->countAllResults());
        self::assertSame(0, $db->table('auth_identities')->whereIn('secret', ['old', 'unused'])->countAllResults());
        self::assertSame(1, $db->table('auth_identities')->where('type', 'magic-link')->countAllResults());
        self::assertSame('owner.credentials_reset', $db->table('audit_events')->get()->getRow()->action_code);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testStaleFailedSuccessfulAndRepeatedAcceptance(): void
    {
        $db = new TransferConnection(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '']);
        TransferDatabase::useConnection($db);
        foreach ([
            'users' => 'id INTEGER PRIMARY KEY, username, active, deleted_at',
            'auth_groups_users' => 'user_id, "group"',
            'tenants' => 'id, public_id, status',
            'tenant_memberships' => 'id INTEGER PRIMARY KEY, tenant_id, user_id, public_id, role, status, activated_at, deactivated_at, updated_at, created_by_user_id, created_at',
            'membership_permission_grants' => 'tenant_id, membership_id, permission_code, revoked_at, revoked_by_user_id',
            'shops' => 'id, tenant_id',
            'auth_remember_tokens' => 'user_id',
            'auth_identities' => 'user_id, type, secret, secret2',
            'audit_events' => 'id INTEGER PRIMARY KEY, public_id, tenant_id, shop_id, actor_type, actor_user_id, actor_membership_id, actor_device_id, action_code, category, resource_type, resource_public_id, reason, change_metadata, caused_by_audit_event_id, correlation_id, sync_operation_id, ip_address, user_agent_hash, occurred_at, created_at',
            'sync_generations' => 'id, generation_uuid, status',
            'sync_changes' => 'id INTEGER PRIMARY KEY, sync_generation_id, tenant_id, shop_id, resource_type, resource_public_id, change_kind, changed_at, caused_by_operation_id, correlation_id',
        ] as $table => $fields) {
            $db->query("CREATE TABLE $table ($fields)");
        }
        $service = new OwnerLifecycleService($db, new AuditService($db, service('requestContext')), service('userSessionRevocation'));
        $old = Uuid::v4();
        $db->query("CREATE UNIQUE INDEX active_owner ON tenant_memberships(tenant_id) WHERE status='ACTIVE' AND role='PRIMARY_OWNER'");
        $db->query('INSERT INTO shops VALUES (2, 1)');
        $tenant = Uuid::v4();
        $db->query("INSERT INTO tenants VALUES (1,?,'ACTIVE')", [$tenant]);
        $db->query("INSERT INTO auth_groups_users VALUES (9,'platform_admin')");
        $db->query("INSERT INTO users VALUES (6,'incoming',1,NULL)");
        $db->query("INSERT INTO auth_identities VALUES (6,'email_password','new@example.org','hash')");
        $db->query("INSERT INTO tenant_memberships (id,tenant_id,user_id,public_id,role,status) VALUES
            (3,1,5,?,'PRIMARY_OWNER','ACTIVE')", [$old]);
        $db->query("INSERT INTO sync_generations VALUES (1,?,'ACTIVE')", [Uuid::v4()]);
        $first = $service->reassign($tenant, $old, 'new@example.org', 9, 'Change owner', true);
        $firstInvite = $db->table('audit_events')->get()->getRow()->public_id;
        $again = $service->reassign($tenant, $old, 'new@example.org', 9, 'Resend invitation', true);
        self::assertSame($first, $again);
        self::assertSame('INVITED', $again['membership_status']);
        self::assertSame('ACTIVE', $db->table('tenant_memberships')->where('id', 3)->get()->getRow()->status);
        $new = $first['owner_membership_public_id'];
        $invite = $db->table('audit_events')->orderBy('id', 'DESC')->get()->getRow()->public_id;
        $db->query('DELETE FROM sync_generations');
        $db->query("INSERT INTO tenant_memberships (id,tenant_id,user_id,public_id,role,status) VALUES (7,1,8,?,'PRIMARY_OWNER','INVITED')", [Uuid::v4()]);
        $db->query("INSERT INTO auth_identities (user_id,type) VALUES (5,'email_password'),(5,'magic-link'),(6,'magic-link')");
        $db->query('INSERT INTO auth_remember_tokens VALUES (5), (6)');
        $target = ['tenant_id' => 1, 'shop_id' => 2, 'membership_id' => 4, 'membership_public_id' => $new, 'user_id' => 6];
        $active = fn () => $db->table('tenant_memberships')->where('status', 'ACTIVE')->get()->getRow()->public_id;

        foreach ([$firstInvite => 'OWNER_STATE_CHANGED', $invite => 'SYNC_GENERATION_UNAVAILABLE'] as $id => $expected) {
            $db->transBegin();
            try {
                $service->acceptTransfer($target, $id);
                self::fail('Invalid transfer succeeded.');
            } catch (ApiException $e) {
                self::assertSame($expected, $e->errorCode);
            } finally {
                $db->transRollback();
            }
            self::assertSame($old, $active());
            self::assertSame(2, $db->table('audit_events')->countAllResults());
            self::assertSame(2, $db->table('auth_remember_tokens')->countAllResults());
        }

        $db->query("INSERT INTO sync_generations VALUES (1,?,'ACTIVE')", [Uuid::v4()]);
        $db->transBegin();
        self::assertSame(5, $service->acceptTransfer($target, $invite));
        $db->transCommit();
        self::assertSame($new, $active());
        self::assertSame('DEACTIVATED', $db->table('tenant_memberships')->where('id', 7)->get()->getRow()->status);
        self::assertSame(0, $db->table('auth_remember_tokens')->countAllResults());
        self::assertSame(2, $db->table('auth_identities')->countAllResults());
        self::assertSame(5, $db->table('sync_changes')->countAllResults());
        self::assertSame(4, $db->table('audit_events')->countAllResults());
        $db->transBegin();
        try {
            $service->acceptTransfer($target, $invite);
            self::fail('Repeated transfer succeeded.');
        } catch (ApiException $e) {
            self::assertSame('OWNER_STATE_CHANGED', $e->errorCode);
        } finally {
            $db->transRollback();
            $db->close();
        }
    }
}
