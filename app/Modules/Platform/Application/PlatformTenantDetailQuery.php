<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application;

use App\Exceptions\ApiException;
use App\Support\UtcTimestamp;
use App\Modules\Subscription\Application\SubscriptionQuery;
use CodeIgniter\Database\BaseConnection;

final class PlatformTenantDetailQuery
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** @return array<string, mixed> */
    public function find(string $publicId, bool $showInvitations = false): array
    {
        if (! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $publicId)) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Tenant not found.', 404);
        }

        $tenant = $this->db->query(<<<'SQL'
SELECT t.id AS tenant_internal_id,
       s.id AS shop_internal_id,
       t.public_id AS tenant_public_id,
       t.legal_or_business_name AS business_name,
       t.status AS tenant_status,
       t.status_reason,
       t.activated_at,
       t.suspended_at,
       t.closed_at,
       t.created_at AS tenant_created_at,
       s.public_id AS shop_public_id,
       s.name AS shop_name,
       s.status AS shop_status,
       s.contact_phone,
       s.contact_email,
       s.address_line_1,
       s.address_line_2,
       s.city_town,
       s.state_region,
       s.country_code,
       s.timezone_name,
       s.currency_code
FROM tenants t
LEFT JOIN shops s ON s.tenant_id = t.id
WHERE t.public_id = ?
LIMIT 1
SQL, [$publicId])->getRowArray();

        if ($tenant === null) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'Tenant not found.', 404);
        }

        $periods = SubscriptionQuery::PERIODS;
        $asOf = UtcTimestamp::now();
        $tenantId = (int) $tenant['tenant_internal_id'];
        $shopId = $tenant['shop_internal_id'] === null ? null : (int) $tenant['shop_internal_id'];
        $owner = $this->db->query(<<<'SQL'
SELECT m.public_id AS membership_public_id,
       m.status AS membership_status,
       m.created_at AS invited_at,
       m.activated_at,
       u.username AS owner_name,
       i.secret AS owner_email
FROM tenant_memberships m
INNER JOIN users u ON u.id = m.user_id
LEFT JOIN auth_identities i ON i.user_id = u.id AND i.type = 'email_password'
WHERE m.tenant_id = ?
  AND m.role = 'PRIMARY_OWNER'
  AND m.status IN ('ACTIVE', 'INVITED')
ORDER BY CASE WHEN m.status = 'ACTIVE' THEN 0 ELSE 1 END, m.created_at DESC
LIMIT 1
SQL, [$tenantId])->getRowArray();
        $invitations = [];
        if ($showInvitations && $tenant['tenant_status'] === 'ACTIVE') {
            $invitations = $this->db->query(<<<'SQL'
SELECT i.secret AS email, a.created_at AS invited_at,
       JSON_UNQUOTE(JSON_EXTRACT(a.change_metadata, '$.expected_owner_public_id')) AS expected_owner
FROM tenant_memberships m
JOIN auth_identities i ON i.user_id = m.user_id AND i.type = 'email_password'
JOIN audit_events a ON a.id = (
    SELECT MAX(e.id) FROM audit_events e
    WHERE e.tenant_id = m.tenant_id AND e.resource_type = 'tenant_membership'
      AND e.resource_public_id = m.public_id AND e.action_code = 'owner.transfer_invited'
)
WHERE m.tenant_id = ? AND m.role = 'PRIMARY_OWNER' AND m.status = 'INVITED'
ORDER BY a.id DESC LIMIT 20
SQL, [$tenantId])->getResultArray();
        }
        $staffCount = (int) $this->db->table('tenant_memberships')
            ->where(['tenant_id' => $tenantId, 'role' => 'STAFF', 'status' => 'ACTIVE'])
            ->countAllResults();

        $currentCount = (int) ($this->db->query(
            "SELECT COUNT(*) AS total FROM {$periods} s WHERE tenant_id = ? AND starts_at <= ? AND ends_at > ?",
            [$tenantId, $asOf, $asOf],
        )->getRowArray()['total'] ?? 0);

        $currentRows = $this->db->query(<<<SQL
SELECT sub.public_id,
       sub.entitlement_type,
       sub.plan_code_snapshot AS plan_code,
       sub.starts_at,
       sub.ends_at,
       sub.max_active_staff_snapshot,
       plan.name AS plan_name
FROM {$periods} sub
INNER JOIN subscription_plans plan ON plan.id = sub.subscription_plan_id
WHERE sub.tenant_id = ?
  AND sub.starts_at <= ?
  AND sub.ends_at > ?
ORDER BY sub.starts_at DESC, sub.id DESC
LIMIT 2
SQL, [$tenantId, $asOf, $asOf])->getResultArray();

        $next = $this->db->query(<<<SQL
SELECT sub.public_id,
       sub.entitlement_type,
       sub.plan_code_snapshot AS plan_code,
       sub.starts_at,
       sub.ends_at,
       sub.max_active_staff_snapshot,
       plan.name AS plan_name
FROM {$periods} sub
INNER JOIN subscription_plans plan ON plan.id = sub.subscription_plan_id
WHERE sub.tenant_id = ?
  AND sub.starts_at > ?
ORDER BY sub.starts_at ASC, sub.id ASC
LIMIT 1
SQL, [$tenantId, $asOf])->getRowArray();

        $history = $this->db->query(<<<SQL
SELECT sub.public_id,
       sub.entitlement_type,
       sub.plan_code_snapshot AS plan_code,
       sub.starts_at,
       sub.ends_at,
       sub.max_active_staff_snapshot,
       plan.name AS plan_name
FROM {$periods} sub
INNER JOIN subscription_plans plan ON plan.id = sub.subscription_plan_id
WHERE sub.tenant_id = ?
  AND sub.ends_at <= ?
ORDER BY sub.ends_at DESC, sub.id DESC
LIMIT 3
SQL, [$tenantId, $asOf])->getResultArray();

        $current = $currentCount === 1 ? ($currentRows[0] ?? null) : null;

        $domain = null;
        if ($shopId !== null) {
            $domain = $this->db->table('shop_domains')
                ->select('hostname, verification_status, certificate_status, is_active, is_primary, verified_at, activated_at')
                ->where(['tenant_id' => $tenantId, 'shop_id' => $shopId, 'is_active' => 1, 'is_primary' => 1])
                ->get()->getRowArray();
        }

        $devices = ['state' => 'UNAVAILABLE', 'registered' => null, 'active' => null, 'revoked' => null];
        if ($this->db->tableExists('registered_devices')) {
            $deviceFields = $this->db->getFieldNames('registered_devices');
            $deviceReady = array_diff(['status', 'tenant_id', 'shop_id', 'public_id', 'credential_hash'], $deviceFields) === [];
        } else {
            $deviceReady = false;
        }
        if ($deviceReady) {
            $counts = $this->db->query(
                "SELECT COUNT(*) AS registered,
                    SUM(CASE WHEN status = 'ACTIVE' THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN status = 'REVOKED' THEN 1 ELSE 0 END) AS revoked
                 FROM registered_devices WHERE tenant_id = ?",
                [$tenantId],
            )->getRowArray() ?? [];
            $devices = [
                'state' => 'AVAILABLE',
                'registered' => (int) ($counts['registered'] ?? 0),
                'active' => (int) ($counts['active'] ?? 0),
                'revoked' => (int) ($counts['revoked'] ?? 0),
            ];
        }

        $sync = ['state' => 'UNAVAILABLE', 'active_generation_count' => null, 'generation_state' => 'UNAVAILABLE'];
        if ($this->db->tableExists('sync_generations') && in_array('status', $this->db->getFieldNames('sync_generations'), true)) {
            $active = (int) $this->db->table('sync_generations')->where('status', 'ACTIVE')->countAllResults();
            $sync = [
                'state' => 'AVAILABLE',
                'active_generation_count' => $active,
                'generation_state' => $active === 1 ? 'READY' : 'ATTENTION',
            ];
        }

        return [
            'tenant' => [
                'public_id' => $tenant['tenant_public_id'],
                'business_name' => $tenant['business_name'],
                'status' => $tenant['tenant_status'],
                'status_reason' => $tenant['status_reason'],
                'activated_at' => $tenant['activated_at'],
                'suspended_at' => $tenant['suspended_at'],
                'closed_at' => $tenant['closed_at'],
                'created_at' => $tenant['tenant_created_at'],
            ],
            'shop' => $tenant['shop_public_id'] === null ? null : [
                'public_id' => $tenant['shop_public_id'],
                'name' => $tenant['shop_name'],
                'status' => $tenant['shop_status'],
                'contact_phone' => $tenant['contact_phone'],
                'contact_email' => $tenant['contact_email'],
                'address_line_1' => $tenant['address_line_1'],
                'address_line_2' => $tenant['address_line_2'],
                'city_town' => $tenant['city_town'],
                'state_region' => $tenant['state_region'],
                'country_code' => $tenant['country_code'],
                'timezone_name' => $tenant['timezone_name'],
                'currency_code' => $tenant['currency_code'],
            ],
            'pending_owner_invitations' => $invitations,
            'primary_owner' => [
                'membership_public_id' => $owner['membership_public_id'] ?? null,
                'membership_status' => $owner['membership_status'] ?? 'NOT_FOUND',
                'owner_name' => $owner['owner_name'] ?? null,
                'owner_email' => $owner['owner_email'] ?? null,
                'invited_at' => $owner['invited_at'] ?? null,
                'activated_at' => $owner['activated_at'] ?? null,
            ],
            'active_staff_count' => $staffCount,
            'entitlements' => [
                'current' => $current,
                'current_count' => $currentCount,
                'integrity_issue' => $currentCount > 1,
                'next' => $next,
                'historical_periods' => $history,
                'history_limit' => 3,
            ],
            'primary_domain' => $domain,
            'devices' => $devices,
            'sync_foundation' => $sync,
            'as_of' => str_replace(' ', 'T', $asOf) . 'Z',
        ];
    }

}
