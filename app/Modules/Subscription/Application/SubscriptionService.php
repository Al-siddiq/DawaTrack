<?php

declare(strict_types=1);

namespace App\Modules\Subscription\Application;

use App\Exceptions\ApiException;
use App\Modules\Access\Application\AccessGate;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditActor;
use App\Modules\Audit\Domain\AuditAppendCommand;
use App\Modules\Audit\Domain\AuditCategory;
use App\Support\SensitiveReason;
use App\Support\UtcTimestamp;
use App\Support\Uuid;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\Sync\Domain\ChangeCommand;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class SubscriptionService
{
    private const ALLOWED_OPERATIONS = [
        'ACTIVATE',
        'RENEW',
        'UPGRADE',
        'DOWNGRADE',
        'EXTEND',
    ];

    private const EVENT_TYPES = [
        'ACTIVATE' => 'CREATED',
        'RENEW' => 'RENEWED',
        'UPGRADE' => 'UPGRADED',
        'DOWNGRADE' => 'DOWNGRADED',
        'EXTEND' => 'EXTENDED',
    ];

    private const MEMBERSHIP_LOCK = 'dawatrack:identity-membership';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function state(string $tenantPublicId, array $input = []): array
    {
        $tenant = $this->tenant($tenantPublicId);
        $id = (int) $tenant['id'];
        $shop = $this->shop($id);
        $now = UtcTimestamp::now();
        $query = new SubscriptionQuery($this->db);
        $access = (new AccessGate($this->db))->evaluate($id, (int) $shop['id'], $now);

        return [
            'as_of' => $now,
            'tenant_status' => $tenant['status'],
            'shop_status' => $shop['status'],
            'access' => ['mode' => $access->mode, 'message' => $access->message],
            'current' => $query->current($id, $now),
            'next' => $this->db->table('subscriptions')->select('public_id,plan_code_snapshot,starts_at,ends_at')
                ->where('tenant_id', $id)->where('starts_at >', $now)->orderBy('starts_at')->get(1)->getRowArray(),
            'active_staff' => $this->activeStaff($id),
            'plans' => $this->db->table('subscription_plans')
                ->select('code,name,max_active_staff,monthly_price_amount,currency_code')
                ->where('is_active', 1)->where('monthly_price_amount IS NOT NULL')
                ->orderBy('monthly_price_amount')->get()->getResultArray(),
            'timeline' => $query->timeline($id, $input, $now),
        ];
    }

    private function shop(int $tenantId, bool $lock = false): array
    {
        $rows = $this->db->query('SELECT id,status FROM shops WHERE tenant_id = ? LIMIT 2' . ($lock ? ' FOR UPDATE' : ''),
            [$tenantId])->getResultArray();
        if (count($rows) !== 1) {
            throw new ApiException('ONE_SHOP_INVARIANT', 'Check the shop for this business.', 409);
        }

        return $rows[0];
    }

    private function activeStaff(int $tenantId): int
    {
        return $this->db->table('tenant_memberships')
            ->where(['tenant_id' => $tenantId, 'role' => 'STAFF', 'status' => 'ACTIVE'])->countAllResults();
    }

    public function preview(string $tenantPublicId, int $actor, array $input): array
    {
        return $this->process($tenantPublicId, $actor, $input, true);
    }

    public function create(string $tenantPublicId, int $actor, array $input): array
    {
        if (($input['confirmed'] ?? null) !== true || ! is_string($input['review'] ?? null)) {
            throw new ApiException('CONFIRMATION_REQUIRED', 'Review the plan and confirm before saving.', 422);
        }

        return $this->process($tenantPublicId, $actor, $input, false);
    }

    private function process(string $tenantPublicId, int $actor, array $input, bool $preview): array
    {
        $keys = ['operation', 'plan_code', 'reason', 'external_reference', 'starts_at', 'ends_at', 'start_mode', 'days'];
        if (! $preview) {
            unset($input['confirmed']);
            $review = $input['review'];
            unset($input['review']);
        }
        if (array_diff(array_keys($input), $keys) || array_filter($input, static fn ($v) => ! is_string($v))) {
            throw new ApiException('VALIDATION_FAILED', 'Check the plan details.', 422);
        }
        $operation = $this->operation($input);
        $reason = SensitiveReason::require(
            (string) ($input['reason'] ?? ''),
        );
        $reference = $this->externalReference($input);

        /*
         * Resolve the Tenant before advisory-lock acquisition so that the
         * lock name is stable. The Tenant row is read again using
         * SELECT ... FOR UPDATE inside the transaction.
         */
        $tenant = $this->tenant($tenantPublicId);
        $tenantId = (int) $tenant['id'];

        $subscriptionLock = 'dawatrack:subscription:' . $tenantId;

        $this->lock(self::MEMBERSHIP_LOCK);

        try {
            $this->lock($subscriptionLock);
        } catch (Throwable $exception) {
            $this->releaseLock(self::MEMBERSHIP_LOCK);

            throw $exception;
        }

        try {
            $this->db
                ->transException(true)
                ->transBegin();

            try {
                $tenant = $this->lockTenant($tenantId);

                if ($tenant['status'] === 'CLOSED') {
                    throw new ApiException(
                        'CLOSED',
                        'A closed Tenant cannot receive a new entitlement.',
                        403,
                    );
                }

                if ($tenant['status'] === 'ONBOARDING') {
                    throw new ApiException('CONFLICT', 'The Owner must activate the business first.', 409);
                }
                $shop = $this->shop($tenantId, true);
                $now = UtcTimestamp::now();
                $mode = $input['start_mode'] ?? 'DATE';
                if (! in_array($mode, ['NOW', 'DATE', 'BOUNDARY'], true)) {
                    throw new ApiException('VALIDATION_FAILED', 'Choose when the plan starts.', 422);
                }
                $latest = $this->db->table('subscriptions')->where('tenant_id', $tenantId)
                    ->orderBy('starts_at', 'DESC')->orderBy('id', 'DESC')->get(1)->getRowArray();
                $current = (new SubscriptionQuery($this->db))->current($tenantId, $now);
                $lastBooked = $latest['public_id'] ?? null;
                $immediateUpgrade = $operation === 'UPGRADE' && $mode === 'NOW';
                if ($immediateUpgrade) {
                    if (($current['entitlement_type'] ?? '') !== 'PAID') {
                        throw new ApiException('CONFLICT', 'An immediate upgrade needs an active paid plan.', 409);
                    }
                    $latest = $this->db->table('subscriptions')->where('tenant_id', $tenantId)
                        ->where('public_id', $current['public_id'])->get()->getRowArray();
                }

                $planCode = strtoupper(
                    trim((string) ($input['plan_code'] ?? '')),
                );

                if (($operation === 'EXTEND') !== ($planCode === 'TRIAL')) {
                    throw new ApiException('VALIDATION_FAILED', 'Only a Trial extension can use the Trial plan.', 422);
                }
                $plan = $this->db->query('SELECT * FROM subscription_plans WHERE code = ? AND is_active = 1 FOR UPDATE',
                    [$planCode])->getRowArray();
                if (! $plan) {
                    throw new ApiException('VALIDATION_FAILED', 'Choose an available plan.', 422);
                }
                if ($operation === 'ACTIVATE' && ($latest['entitlement_type'] ?? '') === 'PAID') {
                    throw new ApiException('CONFLICT', 'Use renewal or change the existing paid plan.', 409);
                }
                if (in_array($operation, ['UPGRADE', 'DOWNGRADE', 'RENEW'], true) && ($latest['entitlement_type'] ?? '') !== 'PAID') {
                    throw new ApiException('CONFLICT', 'Choose Start plan access for the first paid period.', 409);
                }
                if ($mode === 'BOUNDARY' && ! $latest) {
                    throw new ApiException('CONFLICT', 'There is no prior plan end to use.', 409);
                }
                $start = $mode === 'DATE' ? $this->date($input['starts_at'] ?? '', 'starts_at')
                    : new DateTimeImmutable($mode === 'NOW' ? $now : $latest['ends_at'], new DateTimeZone('UTC'));
                if ($operation === 'EXTEND') {
                    $days = $input['days'] ?? '';
                    if ($mode !== 'BOUNDARY' || ! preg_match('/^(?:[1-9]|[12][0-9]|30)$/D', $days)) {
                        throw new ApiException('VALIDATION_FAILED', 'Extend the Trial by 1 to 30 whole days.', 422);
                    }
                    $end = $start->modify("+{$days} days");
                } elseif ($immediateUpgrade && ($input['ends_at'] ?? '') === '') {
                    $end = new DateTimeImmutable($latest['ends_at'], new DateTimeZone('UTC'));
                } else {
                    $end = $this->date($input['ends_at'] ?? '', 'ends_at');
                }
                if ($end <= $start) {
                    throw new ApiException(
                        'VALIDATION_FAILED',
                        'End must be after start.',
                        422,
                        [
                            'ends_at' => [
                                'Use a half-open period whose end is after its start.',
                            ],
                        ],
                    );
                }

                $startText = $start->format('Y-m-d H:i:s.u');
                $endText = $end->format('Y-m-d H:i:s.u');

                $this->validateOperation(
                    $operation,
                    $planCode,
                    $plan,
                    $latest,
                    $start,
                    $end,
                    $startText,
                    $now,
                );

                if ($startText < $now && $operation !== 'EXTEND') {
                    throw new ApiException('CONFLICT', 'Choose now or a future start date.', 409);
                }
                if ($endText <= $now || ($immediateUpgrade && $endText < $latest['ends_at'])) {
                    throw new ApiException('CONFLICT', 'Choose a future end that preserves all remaining paid time.', 409);
                }
                if (! $immediateUpgrade && $latest && $startText < $latest['ends_at']) {
                    throw new ApiException('SUBSCRIPTION_OVERLAP', 'A plan already covers that time. Check the last scheduled end.', 409);
                }
                $activeStaff = $this->activeStaff($tenantId);
                if ($activeStaff > (int) $plan['max_active_staff']) {
                    throw new ApiException(
                        'SUBSCRIPTION_STAFF_CAP_CONFLICT',
                        "This plan allows {$plan['max_active_staff']} active staff. You have {$activeStaff}. No one was removed.",
                        409,
                        [
                            'active_staff' => [
                                (string) $activeStaff,
                            ],
                            'target_limit' => [
                                (string) $plan['max_active_staff'],
                            ],
                        ],
                    );
                }

                $overlap = $this->db->query('SELECT id FROM ' . SubscriptionQuery::PERIODS . ' s
                    WHERE tenant_id = ? AND starts_at < ? AND ends_at > ? AND id <> ? LIMIT 1',
                    [$tenantId, $endText, $startText, $immediateUpgrade ? $latest['id'] : 0])->getRowArray();
                if ($overlap) {
                    throw new ApiException('SUBSCRIPTION_OVERLAP', 'A scheduled plan covers part of this period.', 409);
                }

                $access = (new AccessGate($this->db))->evaluate($tenantId, (int) $shop['id'], $now);
                $price = $this->priceSnapshot($plan);
                // NOW is recomputed under lock. A changed predecessor invalidates retries.
                $fingerprint = hash('sha256', json_encode([
                    $tenantPublicId, $actor, $operation, $plan, $tenant['status'], $shop,
                    $current['public_id'] ?? null, $latest['public_id'] ?? null, $lastBooked, $activeStaff,
                    $mode, $mode === 'NOW' ? null : $startText, $endText, $reference, $reason,
                ], JSON_THROW_ON_ERROR));
                if ($preview) {
                    $this->db->transRollback();

                    return [
                        'review' => $fingerprint, 'starts_at' => $startText, 'ends_at' => $endText,
                        'plan' => $plan['name'], 'amount' => $price, 'currency' => $plan['currency_code'],
                        'active_staff' => $activeStaff, 'limit' => (int) $plan['max_active_staff'],
                        'access_now' => $access->mode, 'access_at_start' => $access->mode === 'BLOCKED' ? 'BLOCKED' : 'FULL',
                    ];
                }
                if (! hash_equals($fingerprint, $review)) {
                    throw new ApiException('STALE_REVIEW', 'Plan details have changed. Review them again.', 409);
                }

                $publicId = Uuid::v4();
                $createdAt = UtcTimestamp::now();

                $this->db
                    ->table('subscriptions')
                    ->insert([
                        'public_id' => $publicId,
                        'tenant_id' => $tenantId,
                        'subscription_plan_id' => $plan['id'],
                        'entitlement_type' => $planCode === 'TRIAL'
                            ? 'TRIAL'
                            : 'PAID',
                        'starts_at' => $startText,
                        'ends_at' => $endText,
                        'plan_code_snapshot' => $plan['code'],
                        'max_active_staff_snapshot' => $plan['max_active_staff'],
                        'price_amount_snapshot' => $price,
                        'currency_code' => $plan['currency_code'] ?? 'NGN',
                        'external_reference' => $reference,
                        'supersedes_subscription_id' => $latest['id'] ?? null,
                        'created_by_user_id' => $actor,
                        'reason' => $reason,
                        'created_at' => $createdAt,
                    ]);

                $subscriptionId = (int) $this->db->insertID();

                $this->db
                    ->table('subscription_events')
                    ->insert([
                        'public_id' => Uuid::v4(),
                        'tenant_id' => $tenantId,
                        'subscription_id' => $subscriptionId,
                        'event_type' => self::EVENT_TYPES[$operation],
                        'previous_subscription_id' => $latest['id'] ?? null,
                        'effective_at' => $startText,
                        'external_reference' => $reference,
                        'reason' => $reason,
                        'actor_user_id' => $actor,
                        'created_at' => $createdAt,
                    ]);

                $this->audit->append(new AuditAppendCommand(
                    actor: AuditActor::platformUser($actor, $tenantId),
                    actionCode: 'subscription.' . strtolower($operation),
                    category: AuditCategory::SUBSCRIPTION,
                    resourceType: 'subscription',
                    resourcePublicId: $publicId,
                    reason: $reason,
                    metadata: [
                        'plan_code' => $plan['code'],
                        'starts_at' => $startText,
                        'ends_at' => $endText,
                        'max_active_staff' => (int) $plan['max_active_staff'],
                        'operation' => $operation,
                    ],
                ));
                (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand($tenantId, null, 'subscription', $publicId)]);

                if (! $this->db->transCommit()) {
                    throw new ApiException(
                        'REQUEST_FAILED',
                        'Subscription could not be committed.',
                        500,
                    );
                }
            } catch (Throwable $exception) {
                $this->db->transRollback();

                throw $exception;
            }
        } finally {
            $this->releaseLock($subscriptionLock);
            $this->releaseLock(self::MEMBERSHIP_LOCK);
        }

        return ['public_id' => $publicId, 'starts_at' => $startText, 'ends_at' => $endText, 'plan_code' => $planCode];
    }

    public function recordExpiries(int $actor): int
    {
        $count = 0;

        $cutoff = UtcTimestamp::now();
        $after = 0;
        do {
            $expiredSubscriptions = $this->db->query('SELECT s.id,s.tenant_id,s.public_id,s.ends_at
                FROM ' . SubscriptionQuery::PERIODS . " s
                WHERE s.id > ? AND s.ends_at <= ? AND s.ends_at = s.original_ends_at
                  AND NOT EXISTS (SELECT 1 FROM subscription_events e WHERE e.subscription_id=s.id AND e.event_type='EXPIRED')
                ORDER BY s.id LIMIT 100", [$after, $cutoff])->getResultArray();
            foreach ($expiredSubscriptions as $subscription) {
                $after = (int) $subscription['id'];
                $lockName = 'dawatrack:subscription-expiry:'
                    . $subscription['id'];

                $this->lock($lockName);

                try {
                    $this->db
                        ->transException(true)
                        ->transBegin();

                    try {
                        // Serialize with an upgrade that started just before the expiry cutoff.
                        $this->lockTenant((int) $subscription['tenant_id']);
                        $eligible = $this->db->query('SELECT id FROM ' . SubscriptionQuery::PERIODS . ' s
                            WHERE id = ? AND ends_at <= ? AND ends_at = original_ends_at',
                            [$after, $cutoff])->getRowArray();
                        $alreadyRecorded = $this->db
                            ->table('subscription_events')
                            ->where([
                                'subscription_id' => $subscription['id'],
                                'event_type' => 'EXPIRED',
                            ])
                            ->countAllResults() > 0;

                        if (! $eligible || $alreadyRecorded) {
                            if (! $this->db->transCommit()) {
                                throw new ApiException(
                                    'REQUEST_FAILED',
                                    'Subscription expiry check could not be committed.',
                                    500,
                                );
                            }

                            continue;
                        }

                        $createdAt = UtcTimestamp::now();
                        $reason = 'Time-derived entitlement expiry recorded';

                        $this->db
                            ->table('subscription_events')
                            ->insert([
                                'public_id' => Uuid::v4(),
                                'tenant_id' => $subscription['tenant_id'],
                                'subscription_id' => $subscription['id'],
                                'event_type' => 'EXPIRED',
                                'effective_at' => $subscription['ends_at'],
                                'reason' => $reason,
                                'actor_user_id' => $actor,
                                'created_at' => $createdAt,
                            ]);

                        $this->audit->append(new AuditAppendCommand(
                            actor: AuditActor::platformUser($actor, (int) $subscription['tenant_id']),
                            actionCode: 'subscription.expired_recorded',
                            category: AuditCategory::SUBSCRIPTION,
                            resourceType: 'subscription',
                            resourcePublicId: $subscription['public_id'],
                            reason: $reason,
                        ));
                        (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand((int) $subscription['tenant_id'], null, 'subscription', $subscription['public_id'])]);

                        if (! $this->db->transCommit()) {
                            throw new ApiException(
                                'REQUEST_FAILED',
                                'Subscription expiry could not be committed.',
                                500,
                            );
                        }

                        $count++;
                    } catch (Throwable $exception) {
                        $this->db->transRollback();

                        throw $exception;
                    }
                } finally {
                    $this->releaseLock($lockName);
                }
            }
        } while (count($expiredSubscriptions) === 100);

        return $count;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function operation(array $input): string
    {
        $operation = strtoupper(
            trim((string) ($input['operation'] ?? '')),
        );

        if (! in_array($operation, self::ALLOWED_OPERATIONS, true)) {
            throw new ApiException(
                'VALIDATION_FAILED',
                'Choose a supported subscription operation.',
                422,
                [
                    'operation' => [
                        'Choose activate, renew, upgrade, downgrade, or extend.',
                    ],
                ],
            );
        }

        return $operation;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function externalReference(array $input): ?string
    {
        $reference = trim(
            (string) ($input['external_reference'] ?? ''),
        );

        if ($reference === '') {
            return null;
        }

        if (preg_match('/[[:cntrl:]]/', $reference)) {
            throw new ApiException('VALIDATION_FAILED', 'Use one line for the external reference.', 422);
        }
        if (mb_strlen($reference) > 120) {
            throw new ApiException(
                'VALIDATION_FAILED',
                'Reference is too long.',
                422,
                [
                    'external_reference' => [
                        'Use 120 characters or fewer.',
                    ],
                ],
            );
        }

        return $reference;
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed>|null $latest
     */
    private function validateOperation(
        string $operation,
        string $planCode,
        array $plan,
        ?array $latest,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        string $startText,
        string $now,
    ): void {
        if ($operation === 'EXTEND') {
            if (
                $latest === null
                || $latest['plan_code_snapshot'] !== 'TRIAL'
                || $startText !== $latest['ends_at']
            ) {
                throw new ApiException(
                    'CONFLICT',
                    'Trial extension must begin exactly when the latest Trial ends.',
                    409,
                );
            }

            $interval = $start->diff($end);
            $days = (int) $interval->format('%a');

            $hasPartialDay = $interval->h !== 0
                || $interval->i !== 0
                || $interval->s !== 0
                || $interval->f > 0;

            if (
                $hasPartialDay
                || $days < 1
                || $days > 30
            ) {
                throw new ApiException(
                    'VALIDATION_FAILED',
                    'Trial extension must add between 1 and 30 whole days.',
                    422,
                );
            }

            return;
        }

        if (
            in_array(
                $operation,
                ['RENEW', 'UPGRADE', 'DOWNGRADE'],
                true,
            )
            && $latest === null
        ) {
            throw new ApiException(
                'CONFLICT',
                'There is no prior entitlement for this operation.',
                409,
            );
        }

        if ($operation === 'RENEW' && $latest !== null) {
            if ($planCode !== $latest['plan_code_snapshot']) {
                throw new ApiException(
                    'CONFLICT',
                    'Renewal must retain the previous plan; use upgrade or downgrade.',
                    409,
                );
            }

            if ($latest['ends_at'] > $now && $startText !== $latest['ends_at']) {
                throw new ApiException(
                    'CONFLICT',
                    'Renewal must begin exactly when the latest entitlement ends.',
                    409,
                );
            }
        }

        if (
            $operation === 'UPGRADE'
            && $latest !== null
            && (int) $plan['max_active_staff']
                <= (int) $latest['max_active_staff_snapshot']
        ) {
            throw new ApiException(
                'CONFLICT',
                'The selected plan is not an upgrade.',
                409,
            );
        }

        if (
            $operation === 'DOWNGRADE'
            && $latest !== null
            && (int) $plan['max_active_staff']
                >= (int) $latest['max_active_staff_snapshot']
        ) {
            throw new ApiException(
                'CONFLICT',
                'The selected plan is not a downgrade.',
                409,
            );
        }
    }

    /**
     * Prevent an unconfigured paid plan from being recorded as a free
     * immutable entitlement.
     *
     * @param array<string, mixed> $plan
     */
    private function priceSnapshot(array $plan): string
    {
        if ($plan['monthly_price_amount'] === null) {
            throw new ApiException(
                'SUBSCRIPTION_PRICE_NOT_CONFIGURED',
                'The selected plan does not have a configured price.',
                409,
            );
        }

        return (string) $plan['monthly_price_amount'];
    }

    /** @return array<string, mixed> */
    private function tenant(string $publicId): array
    {
        $tenant = $this->db
            ->table('tenants')
            ->where('public_id', $publicId)
            ->get()
            ->getRowArray();

        if ($tenant === null) {
            throw new ApiException(
                'RESOURCE_NOT_FOUND',
                'Tenant not found.',
                404,
            );
        }

        return $tenant;
    }

    /**
     * Lock the Tenant root so subscription changes serialize with
     * Tenant lifecycle transitions.
     *
     * @return array<string, mixed>
     */
    private function lockTenant(int $tenantId): array
    {
        $tenant = $this->db
            ->query(
                'SELECT * FROM tenants WHERE id = ? FOR UPDATE',
                [$tenantId],
            )
            ->getRowArray();

        if ($tenant === null) {
            throw new ApiException(
                'RESOURCE_NOT_FOUND',
                'Tenant not found.',
                404,
            );
        }

        return $tenant;
    }

    private function lock(string $name): void
    {
        $row = $this->db
            ->query(
                'SELECT GET_LOCK(?, 10) AS acquired',
                [$name],
            )
            ->getRowArray();

        if ((int) ($row['acquired'] ?? 0) !== 1) {
            throw new ApiException(
                'CONFLICT',
                'Another subscription operation is in progress.',
                409,
            );
        }
    }

    private function releaseLock(string $name): void
    {
        $this->db->query(
            'SELECT RELEASE_LOCK(?)',
            [$name],
        );
    }

    private function date(
        string $value,
        string $field,
    ): DateTimeImmutable {
        $value = trim($value);
        if (preg_match('/[+-](?:1[5-9]|[2-9][0-9]):|[+-]14:(?!00)|[+-]\d{2}:[6-9]\d$/', $value)) {
            throw new ApiException('VALIDATION_FAILED', 'Enter a valid UTC offset.', 422);
        }

        if (
            preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/',
                $value,
            ) !== 1
        ) {
            throw new ApiException(
                'VALIDATION_FAILED',
                'Enter valid ISO-8601 entitlement dates.',
                422,
                [
                    $field => [
                        'Use an ISO-8601 date and time.',
                    ],
                ],
            );
        }

        try {
            $date = new DateTimeImmutable(
                $value,
                new DateTimeZone('UTC'),
            );
        } catch (Throwable) {
            throw new ApiException(
                'VALIDATION_FAILED',
                'Enter valid UTC entitlement dates.',
                422,
                [
                    $field => [
                        'Enter a valid date and time.',
                    ],
                ],
            );
        }

        $errors = DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw new ApiException('VALIDATION_FAILED', 'Enter a valid calendar date.', 422);
        }

        return $date->setTimezone(
            new DateTimeZone('UTC'),
        );
    }
}
