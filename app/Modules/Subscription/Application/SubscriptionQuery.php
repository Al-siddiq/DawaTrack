<?php

declare(strict_types=1);

namespace App\Modules\Subscription\Application;

use App\Exceptions\ApiException;
use App\Support\UtcTimestamp;
use CodeIgniter\Database\BaseConnection;

final class SubscriptionQuery
{
    // Preserve the purchased end. Only an explicit, linked paid upgrade can shorten access.
    public const PERIODS = <<<'SQL'
(
    SELECT p.id, p.tenant_id, p.public_id, p.entitlement_type, p.starts_at,
           p.ends_at AS original_ends_at, COALESCE(u.starts_at, p.ends_at) AS ends_at,
           p.subscription_plan_id, p.plan_code_snapshot, p.max_active_staff_snapshot,
           p.price_amount_snapshot, p.currency_code, p.external_reference, p.reason, p.created_at
    FROM subscriptions p
    LEFT JOIN subscriptions u ON u.tenant_id = p.tenant_id AND u.supersedes_subscription_id = p.id
      AND p.entitlement_type = 'PAID' AND u.entitlement_type = 'PAID'
      AND u.starts_at >= p.starts_at AND u.starts_at < p.ends_at AND u.ends_at >= p.ends_at
      AND u.max_active_staff_snapshot > p.max_active_staff_snapshot
      AND EXISTS (SELECT 1 FROM subscription_events ev WHERE ev.tenant_id = p.tenant_id
          AND ev.subscription_id = u.id AND ev.previous_subscription_id = p.id
          AND ev.event_type = 'UPGRADED' AND ev.effective_at = u.starts_at)
)
SQL;

    private const FIELDS = 's.public_id,s.entitlement_type,s.starts_at,s.ends_at,s.original_ends_at,
        s.plan_code_snapshot,s.max_active_staff_snapshot,s.price_amount_snapshot,s.currency_code,
        s.external_reference,s.reason,s.created_at,p.name AS plan_name';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function current(int $tenantId, string $now): ?array
    {
        $rows = $this->db->query('SELECT ' . self::FIELDS . ' FROM ' . self::PERIODS . ' s
            JOIN subscription_plans p ON p.id = s.subscription_plan_id
            WHERE s.tenant_id = ? AND s.starts_at <= ? AND s.ends_at > ? LIMIT 2',
            [$tenantId, $now, $now])->getResultArray();
        if (count($rows) > 1) {
            throw new ApiException('SUBSCRIPTION_OVERLAP', 'More than one plan is active. Contact support.', 409);
        }

        return $rows[0] ?? null;
    }

    public function scheduledReduction(int $tenantId, string $now, int $current): ?array
    {
        return $this->db->query('SELECT max_active_staff_snapshot AS staff_limit, starts_at
            FROM subscriptions WHERE tenant_id = ? AND starts_at > ? AND max_active_staff_snapshot < ?
            ORDER BY max_active_staff_snapshot, starts_at LIMIT 1', [$tenantId, $now, $current])->getRowArray();
    }

    /** Existing Owner workspace response. */
    public function forTenant(int $tenantId, ?string $now = null): array
    {
        $now ??= UtcTimestamp::now();
        $result = ['current_entitlement' => $this->current($tenantId, $now),
            'historical_periods' => [], 'future_periods' => []];
        $rows = $this->db->query('SELECT ' . self::FIELDS . ' FROM ' . self::PERIODS . ' s
            JOIN subscription_plans p ON p.id = s.subscription_plan_id
            WHERE s.tenant_id = ? ORDER BY s.starts_at, s.id', [$tenantId])->getResultArray();
        foreach ($rows as $row) {
            if ($row['ends_at'] <= $now) {
                $result['historical_periods'][] = $row;
            } elseif ($row['starts_at'] > $now) {
                $result['future_periods'][] = $row;
            }
        }
        $result['historical_periods'] = array_reverse($result['historical_periods']);
        $result['events'] = $this->db->query('SELECT e.public_id,e.event_type,e.effective_at,e.external_reference,
            e.reason,e.created_at,s.public_id AS subscription_public_id FROM subscription_events e
            JOIN subscriptions s ON s.id=e.subscription_id AND s.tenant_id=e.tenant_id
            WHERE e.tenant_id=? ORDER BY e.effective_at DESC,e.id DESC', [$tenantId])->getResultArray();

        return $result;
    }

    public function timeline(int $tenantId, array $input, string $now): array
    {
        $view = $input['view'] ?? 'periods';
        $cursor = $input['cursor'] ?? '';
        $limit = filter_var($input['limit'] ?? 20, FILTER_VALIDATE_INT);
        if (! in_array($view, ['periods', 'events'], true) || ! is_string($cursor) || $limit < 1 || $limit > 50
            || array_diff(array_keys($input), ['view', 'cursor', 'limit'])) {
            throw new ApiException('VALIDATION_FAILED', 'Check the history filters.', 422);
        }
        $events = $view === 'events';
        $table = $events ? 'subscription_events' : 'subscriptions';
        $time = $events ? 'effective_at' : 'starts_at';
        $alias = $events ? 'e' : 's';
        $sql = $events
            ? 'SELECT e.public_id,e.event_type,e.effective_at,e.created_at,e.reason,e.external_reference,
                s.public_id AS subscription_public_id,s.plan_code_snapshot FROM subscription_events e
                JOIN subscriptions s ON s.id=e.subscription_id AND s.tenant_id=e.tenant_id'
            : 'SELECT ' . self::FIELDS . ", EXISTS (SELECT 1 FROM subscription_events x
                WHERE x.subscription_id=s.id AND x.tenant_id=s.tenant_id AND x.event_type='EXPIRED') AS expiry_recorded
                FROM " . self::PERIODS . ' s JOIN subscription_plans p ON p.id=s.subscription_plan_id';
        $sql .= " WHERE {$alias}.tenant_id = ?";
        $args = [$tenantId];
        if ($cursor !== '') {
            $row = $this->db->table($table)->select("id, {$time}")
                ->where(['tenant_id' => $tenantId, 'public_id' => $cursor])->get()->getRowArray();
            if (! $row) {
                throw new ApiException('VALIDATION_FAILED', 'Reload plan history.', 422);
            }
            $sql .= " AND ({$alias}.{$time}, {$alias}.id) < (?, ?)";
            array_push($args, $row[$time], $row['id']);
        }
        $rows = $this->db->query($sql . " ORDER BY {$alias}.{$time} DESC, {$alias}.id DESC LIMIT " . ($limit + 1), $args)->getResultArray();
        $more = count($rows) > $limit;
        if ($more) {
            array_pop($rows);
        }
        if (! $events) {
            foreach ($rows as &$item) {
                $item['state'] = $item['original_ends_at'] !== $item['ends_at'] ? 'Replaced by upgrade'
                    : ($item['starts_at'] > $now ? 'Scheduled' : ($item['ends_at'] > $now ? 'Current'
                    : ($item['expiry_recorded'] ? 'Expiry recorded' : 'Expiry pending')));
            }
            unset($item);
        }

        return ['view' => $view, 'items' => $rows, 'next_cursor' => $more ? end($rows)['public_id'] : null];
    }
}
