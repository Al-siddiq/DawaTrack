<?php

declare(strict_types=1);

namespace App\Modules\TenantShop\Application;

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditActor;
use App\Modules\Audit\Domain\AuditAppendCommand;
use App\Modules\Audit\Domain\AuditCategory;
use App\Support\UtcTimestamp;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\Sync\Domain\ChangeCommand;
use App\Modules\Sync\Domain\ChangeKind;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final class PlatformLifecycleService
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditService $audit,
    ) {
    }

    public function tenant(
        string $publicId,
        string $action,
        int $actor,
        array $input,
    ): void {
        $reason = PlatformAccessReview::reason($input);

        if ($this->db->transDepth !== 0 || !$this->db->transException(true)->transBegin()) {
            throw new ApiException('REQUEST_FAILED', 'Could not start the access change.', 500);
        }

        try {
            $review = PlatformAccessReview::read($this->db, $input['tenant_public_id'], true);
            $review->check($input, $publicId);
            $tenant = $review->tenant;
            $from = (string) $tenant['status'];
            $target = $this->tenantTarget(
                $action,
                $from,
            );

            $now = UtcTimestamp::now();

            $changes = [
                'status' => $target,
                'status_reason' => $reason,
                'updated_at' => $now,
            ];

            if ($action === 'suspend') {
                $changes['suspended_at'] = $now;
            } elseif ($action === 'reactivate') {
                $changes['activated_at'] = $now;
                $changes['suspended_at'] = null;
            } else {
                $changes['closed_at'] = $now;
            }

            /*
             * The row is already locked, but retaining the expected status
             * in the UPDATE also provides an explicit stale-writer guard.
             */
            $this->db
                ->table('tenants')
                ->where('id', $tenant['id'])
                ->where('status', $from)
                ->update($changes);

            if ($this->db->affectedRows() !== 1) {
                throw new ApiException(
                    'CONFLICT',
                    'The Tenant status changed before this operation could be completed.',
                    409,
                );
            }

            if ($target !== 'ACTIVE') {
                \App\Modules\Device\Application\OfflineTrust::invalidateScope($this->db, 'tenant_id', (int) $tenant['id'], $now);
            }
            $this->audit->append(new AuditAppendCommand(
                actor: AuditActor::platformUser($actor, (int) $tenant['id']),
                actionCode: 'tenant.' . $action,
                category: AuditCategory::TENANT,
                resourceType: 'tenant',
                resourcePublicId: $publicId,
                reason: $reason,
                metadata: [
                    'before' => $from,
                    'after' => $target,
                ],
            ));
            (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand((int) $tenant['id'], null, 'tenant', $publicId, $target === 'ACTIVE' ? ChangeKind::UPSERT : ChangeKind::DEACTIVATE)]);

            if (! $this->db->transCommit()) {
                throw new ApiException(
                    'REQUEST_FAILED',
                    'Tenant lifecycle change could not be committed.',
                    500,
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    public function shop(
        string $publicId,
        string $action,
        int $actor,
        array $input,
    ): void {
        $reason = PlatformAccessReview::reason($input);

        if ($this->db->transDepth !== 0 || !$this->db->transException(true)->transBegin()) {
            throw new ApiException('REQUEST_FAILED', 'Could not start the access change.', 500);
        }

        try {
            $review = PlatformAccessReview::read($this->db, $input['tenant_public_id'], true);
            $review->check($input, $publicId, true);
            if (!in_array($review->tenant['status'], ['ACTIVE', 'SUSPENDED'], true)) {
                throw new ApiException('CONFLICT', 'Shop access cannot change for this business.', 409);
            }
            $shop = $review->shop;
            $from = (string) $shop['status'];
            $target = $this->shopTarget(
                $action,
                $from,
            );

            $now = UtcTimestamp::now();

            $changes = [
                'status' => $target,
                'updated_at' => $now,
            ];

            if ($target === 'ACTIVE') {
                $changes['activated_at'] = $now;
                $changes['deactivated_at'] = null;
            } else {
                $changes['deactivated_at'] = $now;
            }

            $this->db
                ->table('shops')
                ->where('id', $shop['id'])
                ->where('status', $from)
                ->update($changes);

            if ($this->db->affectedRows() !== 1) {
                throw new ApiException(
                    'CONFLICT',
                    'The Shop status changed before this operation could be completed.',
                    409,
                );
            }

            if ($target !== 'ACTIVE') {
                \App\Modules\Device\Application\OfflineTrust::invalidateScope($this->db, 'shop_id', (int) $shop['id'], $now);
            }
            $this->audit->append(new AuditAppendCommand(
                actor: AuditActor::platformUser($actor, (int) $review->tenant['id'], (int) $shop['id']),
                actionCode: 'shop.' . $action,
                category: AuditCategory::TENANT,
                resourceType: 'shop',
                resourcePublicId: $publicId,
                reason: $reason,
                metadata: [
                    'before' => $from,
                    'after' => $target,
                ],
            ));
            (new ChangeSequenceService($this->db, service('requestContext')))->publish([new ChangeCommand((int) $review->tenant['id'], (int) $shop['id'], 'shop', $publicId, $target === 'ACTIVE' ? ChangeKind::UPSERT : ChangeKind::DEACTIVATE)]);

            if (! $this->db->transCommit()) {
                throw new ApiException(
                    'REQUEST_FAILED',
                    'Shop lifecycle change could not be committed.',
                    500,
                );
            }
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }
    }

    private function tenantTarget(
        string $action,
        string $from,
    ): string {
        $target = match ($action) {
            'suspend' => $from === 'ACTIVE'
                ? 'SUSPENDED'
                : null,

            'reactivate' => $from === 'SUSPENDED'
                ? 'ACTIVE'
                : null,

            'close' => in_array(
                $from,
                ['ACTIVE', 'SUSPENDED'],
                true,
            )
                ? 'CLOSED'
                : null,

            default => null,
        };

        if ($target === null) {
            throw new ApiException(
                'CONFLICT',
                'That Tenant lifecycle transition is not valid.',
                409,
            );
        }

        return $target;
    }

    private function shopTarget(
        string $action,
        string $from,
    ): string {
        $target = match ($action) {
            'deactivate' => $from === 'ACTIVE'
                ? 'INACTIVE'
                : null,

            'reactivate' => $from === 'INACTIVE'
                ? 'ACTIVE'
                : null,

            default => null,
        };

        if ($target === null) {
            throw new ApiException(
                'CONFLICT',
                'That Shop lifecycle transition is not valid.',
                409,
            );
        }

        return $target;
    }
}
