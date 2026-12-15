<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Modules\TenantShop\Application\OnboardingService;
use CodeIgniter\Test\CIUnitTestCase;

final class OnboardingCheckTest extends CIUnitTestCase
{
    public function testLostResponseRequiresExactIdentityAndConsistentGraph(): void
    {
        $db = db_connect(['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => ''], false);
        foreach ([
            'tenants' => ['id, public_id, status', "1, 'business', 'ONBOARDING'"],
            'shops' => ['id, tenant_id, status', "2, 1, 'INACTIVE'"],
            'shop_domains' => ['shop_id, tenant_id, domain_type, hostname', "2, 1, 'PLATFORM_SUBDOMAIN', ?"],
            'shop_branding_profiles' => ['shop_id, tenant_id', '2, 1'],
            'tenant_memberships' => ['tenant_id, user_id, role, status', "1, 3, 'PRIMARY_OWNER', 'INVITED'"],
            'auth_identities' => ['user_id, type, secret', "3, 'email_password', 'owner@example.org'"],
            'sync_generations' => ['status', "'ACTIVE'"],
            'subscription_plans' => ['code, is_active', "'TRIAL', 1"],
        ] as $name => [$columns, $values]) {
            $db->query("CREATE TABLE $name ($columns)");
            $db->query("INSERT INTO $name VALUES ($values)", $name === 'shop_domains'
                ? ['sample.' . strtolower(trim((string) env('DAWATRACK_PLATFORM_DOMAIN', 'dawatrack.local')))] : []);
        }
        $db->query('CREATE TABLE subscriptions (tenant_id)');
        $service = new OnboardingService($db, service('auditService'));
        $input = [
            'owner_email' => 'owner@example.org', 'platform_subdomain' => 'sample',
            'business_name' => 'Sample', 'shop_name' => 'Shop', 'owner_name' => 'Owner',
            'address_line_1' => 'One', 'city_town' => 'Town', 'state_region' => 'State', 'reason' => 'Registration',
        ];
        self::assertSame(['ready' => false, 'tenant_public_id' => 'business', 'tenant_status' => 'ONBOARDING'], $service->check($input));
        foreach (['other@example.org', 'owner@example.org'] as $email) {
            if ($email === 'owner@example.org') {
                $db->query('DELETE FROM shop_branding_profiles');
            }
            try {
                $service->check(['owner_email' => $email] + $input);
                self::fail('An inconsistent or mismatched business must never be returned.');
            } catch (ApiException $exception) {
                self::assertSame('HOSTNAME_UNAVAILABLE', $exception->errorCode);
            }
        }
        self::assertSame(1, $db->table('tenants')->countAllResults());
        $db->close();
    }
}
