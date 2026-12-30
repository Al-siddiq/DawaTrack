<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditActor;
use App\Modules\Audit\Domain\AuditAppendCommand;
use App\Modules\Audit\Domain\AuditCategory;
use App\Modules\Sync\Application\ChangeSequenceService;
use App\Modules\Sync\Domain\ChangeCommand;
use App\Modules\Sync\Domain\ChangeKind;
use App\Security\UserSessionRevocationService;
use App\Support\SensitiveReason;
use App\Support\UtcTimestamp;
use App\Support\Uuid;
use CodeIgniter\Database\BaseConnection;
use Throwable;

final class OwnerLifecycleService
{
    private const MEMBERSHIP_LOCK = 'dawatrack:identity-membership';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditService $audit,
        private readonly UserSessionRevocationService $sessionRevocation,
    ) {
    }

    /**
     * @return array{tenant_public_id: string, owner_membership_public_id: string, membership_status: string}
     */
    public function reassign(
        string $tenantPublicId,
        string $expectedCurrentMembershipPublicId,
        string $targetEmail,
        int $adminUserId,
        string $reason,
        bool $confirmed,
        string $targetName = '',
    ): array {
        $reason = SensitiveReason::require($reason);
        $targetEmail = strtolower(trim($targetEmail));
        if (! filter_var($targetEmail, FILTER_VALIDATE_EMAIL) || mb_strlen($targetEmail) > 254) {
            throw new ApiException('VALIDATION_FAILED', 'Enter a valid target Owner email address.', 422, [
                'target_email' => ['Enter a valid email address of no more than 254 characters.'],
            ]);
        }
        if (! $confirmed) {
            throw new ApiException('CONFIRMATION_REQUIRED', 'Confirm the reviewed Primary Owner transfer before continuing.', 422);
        }

        if (mb_strlen(trim($targetName)) > 100) {
            throw new ApiException('VALIDATION_FAILED', 'Enter a name of up to 100 characters.', 422);
        }
        $this->lock();
        try {
            $this->db->transException(true)->transBegin();
            try {
                $tenant = $this->db->query(<<<'SQL'
SELECT t.id AS tenant_id,
       t.public_id AS tenant_public_id,
       t.status AS tenant_status,
       s.id AS shop_id
FROM tenants t
INNER JOIN shops s ON s.tenant_id = t.id
WHERE t.public_id = ?
LIMIT 1
FOR UPDATE
SQL, [$tenantPublicId])->getRowArray();
                if ($tenant === null) {
                    throw new ApiException('RESOURCE_NOT_FOUND', 'Tenant not found.', 404);
                }
                if ($tenant['tenant_status'] !== 'ACTIVE') {
                    throw new ApiException('OWNER_REASSIGNMENT_UNAVAILABLE', 'Owner reassignment is available only after Tenant activation.', 409);
                }
                if ($this->db->table('shops')->where('tenant_id', (int) $tenant['tenant_id'])->countAllResults() !== 1) {
                    throw new ApiException('ONE_SHOP_INVARIANT', 'The Tenant Shop relationship needs Platform Administrator review.', 409);
                }

                $current = $this->db->table('tenant_memberships')
                    ->where([
                        'tenant_id' => (int) $tenant['tenant_id'],
                        'role' => 'PRIMARY_OWNER',
                        'status' => 'ACTIVE',
                    ])->get()->getRowArray();
                if ($current === null || ! hash_equals((string) $current['public_id'], $expectedCurrentMembershipPublicId)) {
                    throw new ApiException('OWNER_STATE_CHANGED', 'The current Primary Owner changed. Reload the Tenant details before trying again.', 409);
                }

                if ($this->db->table('tenant_memberships')->where([
                    'tenant_id' => $tenant['tenant_id'], 'role' => 'PRIMARY_OWNER', 'status' => 'ACTIVE',
                ])->countAllResults() !== 1) {
                    throw new ApiException('OWNER_INVARIANT_FAILED', 'Check the current Owner before inviting another person.', 409);
                }
                $target = auth()->getProvider()->findByCredentials(['email' => $targetEmail]);
                if ($target === null && trim($targetName) !== '') {
                    $provider = auth()->getProvider();
                    $account = new \CodeIgniter\Shield\Entities\User([
                        'username' => trim($targetName), 'email' => $targetEmail,
                        'password' => bin2hex(random_bytes(32)) . '!Aa1', 'active' => 1,
                    ]);
                    if (! $provider->save($account)) {
                        throw new ApiException('OWNER_IDENTITY_UNAVAILABLE', 'Check the name and email for the new Owner.', 422);
                    }
                    $target = $provider->findById((int) $provider->getInsertID());
                    $target->forcePasswordReset();
                    if (! $target->requiresPasswordReset()) {
                        throw new ApiException('OWNER_RESET_FAILED', 'The account could not be prepared.', 500);
                    }
                }
                if ($target === null || ! $target->active || $target->inGroup('platform_admin')) {
                    throw new ApiException('OWNER_IDENTITY_UNAVAILABLE', 'The target identity cannot become a Primary Owner.', 409, [
                        'target_email' => ['Enter a name for a new account or choose an eligible account.'],
                    ]);
                }
                if ((int) $target->id === (int) $current['user_id']) {
                    throw new ApiException('OWNER_UNCHANGED', 'The selected account is already the Primary Owner.', 409);
                }

                $targetMembership = $this->db->table('tenant_memberships')
                    ->where(['tenant_id' => (int) $tenant['tenant_id'], 'user_id' => (int) $target->id])
                    ->get()->getRowArray();
                if ($targetMembership !== null && ($targetMembership['role'] !== 'PRIMARY_OWNER'
                    || ! in_array($targetMembership['status'], ['DEACTIVATED', 'INVITED'], true))) {
                    throw new ApiException('OWNER_IDENTITY_UNAVAILABLE', 'Choose an eligible account without a Staff role.', 409);
                }
                $membershipInvariants = new MembershipInvariantService($this->db);
                $membershipInvariants->assertUserMayActivate(
                    (int) $target->id,
                    $targetMembership === null ? null : (int) $targetMembership['id'],
                );
                $membershipInvariants->assertUserMayBeInvitedAsPrimaryOwner((int) $target->id, (int) $tenant['tenant_id']);

                $now = UtcTimestamp::now();

                $newMembershipPublicId = $targetMembership['public_id'] ?? Uuid::v4();
                $values = [
                    'status' => 'INVITED', 'activated_at' => null, 'deactivated_at' => null,
                    'updated_at' => $now,
                ];
                if ($targetMembership === null) {
                    $this->db->table('tenant_memberships')->insert($values + [
                        'public_id' => $newMembershipPublicId,
                        'tenant_id' => (int) $tenant['tenant_id'],
                        'user_id' => (int) $target->id,
                        'role' => 'PRIMARY_OWNER',
                        'created_by_user_id' => $adminUserId,
                        'created_at' => $now,
                    ]);
                } else {
                    $this->db->table('tenant_memberships')->where('id', $targetMembership['id'])->update($values);
                }

                $tenantId = (int) $tenant['tenant_id'];
                $shopId = (int) $tenant['shop_id'];
                $this->audit->append(new AuditAppendCommand(
                    actor: AuditActor::platformUser($adminUserId, $tenantId, $shopId),
                    actionCode: 'owner.transfer_invited',
                    category: AuditCategory::SECURITY,
                    resourceType: 'tenant_membership',
                    resourcePublicId: $newMembershipPublicId,
                    reason: $reason,
                    metadata: ['expected_owner_public_id' => $current['public_id']],
                ));
                (new ChangeSequenceService($this->db, service('requestContext')))->publish([
                    new ChangeCommand($tenantId, $shopId, 'tenant_membership', $newMembershipPublicId),
                ]);
                if (! $this->db->transCommit()) {
                    throw new ApiException('OWNER_INVITATION_FAILED', 'The invitation could not be saved.', 500);
                }
                return [
                    'tenant_public_id' => $tenantPublicId,
                    'owner_membership_public_id' => $newMembershipPublicId,
                    'membership_status' => 'INVITED',
                ];
            } catch (Throwable $exception) {
                $this->db->transRollback();
                throw $exception;
            }
        } finally {
            $this->releaseLock();
        }
    }

    /** Called inside the activation transaction while holding the membership lock. */
    public function acceptTransfer(array $tenant, string $invitationId): int
    {
        if ($this->db->transDepth < 1) {
            throw new \LogicException('Owner acceptance requires the activation transaction.');
        }
        $targetUserId = (int) $tenant['user_id'];
        $newMembershipPublicId = $tenant['membership_public_id'];
        $targetMembership = ['id' => $tenant['membership_id']];
        $now = UtcTimestamp::now();
        $invitation = $this->db->table('audit_events')
            ->select('public_id, change_metadata')
            ->where(['tenant_id' => $tenant['tenant_id'], 'resource_public_id' => $newMembershipPublicId,
                'action_code' => 'owner.transfer_invited'])
            ->orderBy('id', 'DESC')->get(1)->getRowArray();
        $expected = json_decode($invitation['change_metadata'] ?? '{}', true)['expected_owner_public_id'] ?? '';
        $current = $this->db->table('tenant_memberships')
            ->where(['tenant_id' => $tenant['tenant_id'], 'role' => 'PRIMARY_OWNER', 'status' => 'ACTIVE'])
            ->get(2)->getResultArray();
        if (! $invitation || ! hash_equals($invitation['public_id'], $invitationId)
            || count($current) !== 1 || $current[0]['public_id'] !== $expected) {
            throw new ApiException('OWNER_STATE_CHANGED', 'This invitation is no longer current. Ask for a fresh invitation.', 409);
        }
        $current = $current[0];
        $reason = 'New Owner accepted the invitation.';
        $formerGrantRows = $this->db->table('membership_permission_grants')
            ->select('permission_code')
            ->where(['tenant_id' => (int) $tenant['tenant_id'], 'membership_id' => (int) $current['id']])
            ->where('revoked_at', null)
            ->get()->getResultArray();
        $formerGrantCount = count($formerGrantRows);
        if ($formerGrantCount > 0) {
            $this->db->table('membership_permission_grants')
                ->where(['tenant_id' => (int) $tenant['tenant_id'], 'membership_id' => (int) $current['id']])
                ->where('revoked_at', null)
                ->update(['revoked_by_user_id' => $targetUserId, 'revoked_at' => $now]);
        }
        $targetGrantRows = $this->db->table('membership_permission_grants')
            ->select('permission_code')
            ->where(['tenant_id' => (int) $tenant['tenant_id'], 'membership_id' => (int) $targetMembership['id']])
            ->where('revoked_at', null)
            ->get()->getResultArray();
        $targetGrantCount = count($targetGrantRows);
        if ($targetGrantCount > 0) {
            $this->db->table('membership_permission_grants')
                ->where(['tenant_id' => (int) $tenant['tenant_id'], 'membership_id' => (int) $targetMembership['id']])
                ->where('revoked_at', null)
                ->update(['revoked_by_user_id' => $targetUserId, 'revoked_at' => $now]);
        }

        $this->db->table('tenant_memberships')->where('id', (int) $current['id'])->update([
            'status' => 'DEACTIVATED',
            'deactivated_at' => $now,
            'updated_at' => $now,
        ]);

        $this->db->table('tenant_memberships')->where([
            'id' => $targetMembership['id'], 'public_id' => $newMembershipPublicId,
            'tenant_id' => $tenant['tenant_id'], 'user_id' => $targetUserId, 'role' => 'PRIMARY_OWNER',
        ])
            ->where('status', 'INVITED')->update(['status' => 'ACTIVE', 'activated_at' => $now, 'updated_at' => $now]);
        if ($this->db->affectedRows() !== 1) {
            throw new ApiException('OWNER_STATE_CHANGED', 'This invitation is no longer pending.', 409);
        }
        \App\Modules\Device\Application\OfflineTrust::invalidateScope($this->db, 'membership_id', (int) $current['id'], $now);
        $formerOwnerUserId = (int) $current['user_id'];

        foreach ([$formerOwnerUserId, $targetUserId] as $affectedUserId) {
            $this->db->table('auth_remember_tokens')->where('user_id', $affectedUserId)->delete();
            $this->db->table('auth_identities')
                ->where('user_id', $affectedUserId)
                ->whereIn('type', ['magic-link', 'access_token', 'hmac_sha256', 'email_2fa'])
                ->delete();
        }
        $actor = AuditActor::tenantUser($targetUserId, (int) $targetMembership['id'], (int) $tenant['tenant_id'], (int) $tenant['shop_id']);
        foreach ($formerGrantRows as $grant) {
            $this->audit->append(new AuditAppendCommand(
                actor: $actor,
                actionCode: 'permission.revoked',
                category: AuditCategory::AUTHORIZATION,
                resourceType: 'tenant_membership',
                resourcePublicId: (string) $current['public_id'],
                reason: $reason,
                metadata: [
                    'permission_code' => $grant['permission_code'],
                    'owner_transfer' => true,
                    'former_owner' => true,
                ],
            ));
        }
        foreach ($targetGrantRows as $grant) {
            $this->audit->append(new AuditAppendCommand(
                actor: $actor,
                actionCode: 'permission.revoked',
                category: AuditCategory::AUTHORIZATION,
                resourceType: 'tenant_membership',
                resourcePublicId: (string) $targetMembership['public_id'],
                reason: $reason,
                metadata: [
                    'permission_code' => $grant['permission_code'],
                    'owner_transfer' => true,
                    'former_owner' => false,
                ],
            ));
        }

        $activeOwnerCount = $this->db->table('tenant_memberships')
            ->where(['tenant_id' => (int) $tenant['tenant_id'], 'role' => 'PRIMARY_OWNER', 'status' => 'ACTIVE'])
            ->countAllResults();
        if ($activeOwnerCount !== 1) {
            throw new ApiException('OWNER_INVARIANT_FAILED', 'The Tenant must have exactly one active Primary Owner.', 409);
        }

        $this->audit->append(new AuditAppendCommand(
            actor: $actor,
            actionCode: 'owner.reassigned',
            category: AuditCategory::SECURITY,
            resourceType: 'tenant_membership',
            resourcePublicId: $newMembershipPublicId,
            reason: $reason,
            metadata: [
                'former_owner_membership_public_id' => $current['public_id'],
                'new_owner_membership_public_id' => $newMembershipPublicId,
                'invitation_public_id' => $invitationId,
                'former_owner_grants_revoked' => $formerGrantCount,
                'target_grants_revoked' => $targetGrantCount,
            ],
        ));

        $changes = [
            new ChangeCommand((int) $tenant['tenant_id'], (int) $tenant['shop_id'], 'tenant_membership', (string) $current['public_id'], ChangeKind::DEACTIVATE),
            new ChangeCommand((int) $tenant['tenant_id'], (int) $tenant['shop_id'], 'tenant_membership', $newMembershipPublicId, ChangeKind::UPSERT),
        ];
        // An older invitation must not become valid again if the former Owner returns.
        $pending = $this->db->table('tenant_memberships')->select('id, public_id')
            ->where(['tenant_id' => $tenant['tenant_id'], 'role' => 'PRIMARY_OWNER', 'status' => 'INVITED'])
            ->get()->getResultArray();
        foreach ($pending as $other) {
            $this->db->table('tenant_memberships')->where('id', $other['id'])->update([
                'status' => 'DEACTIVATED', 'deactivated_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->append(new AuditAppendCommand(
                actor: $actor,
                actionCode: 'owner.invitation_superseded',
                category: AuditCategory::SECURITY,
                resourceType: 'tenant_membership',
                resourcePublicId: $other['public_id'],
                reason: 'Another Owner invitation was accepted.',
            ));
            $changes[] = new ChangeCommand((int) $tenant['tenant_id'], (int) $tenant['shop_id'],
                'tenant_membership', $other['public_id'], ChangeKind::DEACTIVATE);
        }
        (new ChangeSequenceService($this->db, service('requestContext')))->publish($changes);

        return $formerOwnerUserId;
    }

    private function lock(): void
    {
        $row = $this->db->query('SELECT GET_LOCK(?, 10) AS acquired', [self::MEMBERSHIP_LOCK])->getRowArray();
        if ((int) ($row['acquired'] ?? 0) !== 1) {
            throw new ApiException('OWNER_BUSY', 'Another Owner operation is in progress. Please retry.', 409);
        }
    }

    private function releaseLock(): void
    {
        $this->db->query('SELECT RELEASE_LOCK(?)', [self::MEMBERSHIP_LOCK]);
    }
}
