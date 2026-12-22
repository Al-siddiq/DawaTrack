<?php

declare(strict_types=1);

namespace App\Modules\Access\Application;

use App\Modules\Subscription\Application\SubscriptionQuery;
use CodeIgniter\Database\BaseConnection;

final class AccessGate
{
    public function __construct(private BaseConnection $database)
    {
    }

    /** A null result clears only the lifecycle check. Entitlements and grants still apply. */
    public function lifecycleDenial(int $tenantId, int $shopId): ?AccessDecision
    {
        $tenant = $this->database->table('tenants')->select('status')->where('id', $tenantId)->get()->getRowArray();
        $shop = $this->database->table('shops')->select('status')->where(['id' => $shopId, 'tenant_id' => $tenantId])->get()->getRowArray();
        if (! $tenant || ! $shop || $tenant['status'] === 'CLOSED') {
            return new AccessDecision('CLOSED', 'This business account is closed.');
        }
        if ($tenant['status'] === 'SUSPENDED' || $shop['status'] !== 'ACTIVE') {
            return new AccessDecision('BLOCKED', 'This shop is temporarily unavailable.');
        }
        if ($tenant['status'] !== 'ACTIVE') {
            return new AccessDecision('BLOCKED', 'Shop onboarding is not complete.');
        }

        return null;
    }

    public function evaluate(int $tenantId, int $shopId, ?string $now = null): AccessDecision
    {
        $denial = $this->lifecycleDenial($tenantId, $shopId);
        if ($denial !== null) {
            return $denial;
        }

        $now ??= \App\Support\UtcTimestamp::now();
        $subscription = (new SubscriptionQuery($this->database))->current($tenantId, $now);
        if (! $subscription) {
            return new AccessDecision('READ_ONLY', 'No plan is active. You can view records but cannot make changes.');
        }

        return new AccessDecision('FULL', 'Access is active.', $subscription['plan_code_snapshot'], $subscription['ends_at']);
    }
}
