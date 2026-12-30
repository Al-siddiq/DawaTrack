<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Exceptions\ApiException;
use App\Modules\Audit\Application\AuditService;
use App\Modules\Audit\Domain\AuditActor;
use App\Modules\Audit\Domain\AuditAppendCommand;
use App\Modules\Audit\Domain\AuditCategory;
use App\Support\SensitiveReason;
use App\Security\UserSessionRevocationService;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Models\UserIdentityModel;
use Throwable;

final class OwnerInvitationService
{
    private const MEMBERSHIP_LOCK = 'dawatrack:identity-membership';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditService $audit,
        private readonly UserSessionRevocationService $sessionRevocation,
    ) {
    }

    /** @return array{delivery_status: string, expires_at: string} */
    public function issueForTenant(string $tenantPublicId, string $expectedMembershipPublicId, int $adminUserId, string $reason, bool $recovery = false): array
    {
        $expectedStatus = $recovery ? 'ACTIVE' : 'INVITED';
        $membership = $this->db->table('tenant_memberships m')
            ->select('m.public_id')
            ->join('tenants t', 't.id = m.tenant_id')
            ->where([
                't.public_id' => $tenantPublicId,
                't.status' => $recovery ? 'ACTIVE' : 'ONBOARDING',
                'm.role' => 'PRIMARY_OWNER',
                'm.status' => $expectedStatus,
            ])
            ->get()->getRowArray();
        if ($membership === null) {
            throw new ApiException('RESOURCE_NOT_FOUND', 'The expected Primary Owner was not found.', 404);
        }
        if (! hash_equals((string) $membership['public_id'], $expectedMembershipPublicId)) {
            throw new ApiException('OWNER_STATE_CHANGED', 'The Primary Owner changed. Refresh Tenant details and try again.', 409);
        }

        return $this->issueForMembership((string) $membership['public_id'], $adminUserId, $reason, $recovery);
    }

    /** @return array{delivery_status: string, expires_at: string} */
    public function issueForMembership(
        string $membershipPublicId,
        int $adminUserId,
        string $reason,
        bool $recovery = false,
        bool $transfer = false,
    ): array {
        $reason = SensitiveReason::require($reason);
        $this->lock();

        try {
            $this->db->transException(true)->transBegin();
            try {
                $membership = $this->db->query(<<<'SQL'
SELECT m.id AS membership_id,
       m.public_id AS membership_public_id,
       m.status AS membership_status,
       m.user_id,
       m.tenant_id,
       t.public_id AS tenant_public_id,
       t.status AS tenant_status,
       s.id AS shop_id,
       i.secret AS owner_email,
       i.force_reset AS owner_force_reset,
       u.active AS user_active
FROM tenant_memberships m
INNER JOIN tenants t ON t.id = m.tenant_id
INNER JOIN shops s ON s.tenant_id = t.id
INNER JOIN users u ON u.id = m.user_id
INNER JOIN auth_identities i ON i.user_id = u.id AND i.type = 'email_password'
WHERE m.public_id = ?
  AND m.role = 'PRIMARY_OWNER'
LIMIT 1
FOR UPDATE
SQL, [$membershipPublicId])->getRowArray();

                if ($membership === null || (int) $membership['user_active'] !== 1) {
                    throw new ApiException('RESOURCE_NOT_FOUND', 'Primary Owner not found.', 404);
                }
                $expectedMembership = $recovery ? 'ACTIVE' : 'INVITED';
                $expectedTenant = ($recovery || $transfer) ? 'ACTIVE' : 'ONBOARDING';
                if ($membership['membership_status'] !== $expectedMembership || $membership['tenant_status'] !== $expectedTenant) {
                    throw new ApiException('OWNER_STATE_CHANGED', 'The Primary Owner state changed. Refresh the Tenant details and try again.', 409);
                }
                if (! $recovery && ! $transfer && (int) ($membership['owner_force_reset'] ?? 0) !== 1) {
                    throw new ApiException('OWNER_PASSWORD_SETUP_REQUIRED', 'The invited Owner must be required to set a new password.', 409);
                }
                if ((! $transfer && $this->db->table('tenant_memberships')->where([
                    'tenant_id' => (int) $membership['tenant_id'],
                    'role' => 'PRIMARY_OWNER',
                    'status' => $expectedMembership,
                ])->countAllResults() !== 1) || $this->db->table('shops')->where('tenant_id', (int) $membership['tenant_id'])->countAllResults() !== 1) {
                    throw new ApiException('OWNER_INVARIANT_FAILED', 'The Tenant Owner or Shop relationship needs Platform Administrator review.', 409);
                }

                $user = auth()->getProvider()->findById((int) $membership['user_id']);
                if ($user === null || $user->inGroup('platform_admin')) {
                    throw new ApiException('RESOURCE_NOT_FOUND', 'Primary Owner not found.', 404);
                }

                if ($recovery) {
                    \App\Modules\Device\Application\OfflineTrust::invalidateScope($this->db, 'user_id', (int) $membership['user_id']);
                    $user->forcePasswordReset();
                    if (! $user->requiresPasswordReset()) {
                        throw new ApiException('OWNER_RESET_FAILED', 'Password reset could not be required.', 500);
                    }
                }
                if (! $transfer) {
                    $this->db->table('auth_remember_tokens')->where('user_id', (int) $membership['user_id'])->delete();
                    $this->db->table('auth_identities')
                        ->where('user_id', (int) $membership['user_id'])
                        ->whereIn('type', ['access_token', 'hmac_sha256', 'email_2fa'])
                        ->delete();
                }
                [$token, $expires] = $this->replaceLink($user);

                $this->audit->append(new AuditAppendCommand(
                    actor: AuditActor::platformUser($adminUserId, (int) $membership['tenant_id'], (int) $membership['shop_id']),
                    actionCode: $recovery ? 'owner.credentials_reset' : 'owner.invitation_issued',
                    category: AuditCategory::SECURITY,
                    resourceType: 'tenant_membership',
                    resourcePublicId: $membership['membership_public_id'],
                    reason: $reason,
                    metadata: [
                        'membership_status' => $membership['membership_status'],
                        'delivery_channel' => 'EMAIL',
                    ],
                ));

                if (! $this->db->transCommit()) {
                    throw new ApiException('OWNER_INVITATION_FAILED', 'The Owner access link could not be prepared.', 500);
                }
            } catch (Throwable $exception) {
                $this->db->transRollback();
                throw $exception;
            }

            if (! $transfer && ! $this->sessionRevocation->revokeAfterOwnerChange((int) $membership['user_id'])) {
                if ($recovery) {
                    throw new ApiException('OWNER_SESSION_REVOCATION_FAILED', 'Password reset is required, but earlier sessions could not be confirmed closed. Contact support before retrying recovery.', 503);
                }
                throw new ApiException('OWNER_SESSION_REVOCATION_FAILED', 'Earlier sessions could not be closed. No email was sent. Check the session service before resending the invitation.', 503);
            }
        } finally {
            $this->releaseLock();
        }

        $delivered = $this->sendMagicLink($membership['owner_email'], $user, $token);
        return [
            'delivery_status' => $delivered ? 'SENT' : 'FAILED',
            'expires_at' => $expires->toDateTimeString(),
        ];
    }

    /** Public sign-in help has no authority to change an Owner or require a reset. */
    public function requestSignInLink(string $email): void
    {
        $this->lock();
        try {
            $this->db->transException(true)->transBegin();
            try {
                $user = auth()->getProvider()->findByCredentials(['email' => $email]);
                if ($user === null || ! $user->active) {
                    $this->db->transRollback();
                    return;
                }
                [$token] = $this->replaceLink($user);
                if (! $this->db->transCommit()) {
                    throw new ApiException('SIGN_IN_LINK_FAILED', 'The link could not be prepared.', 500);
                }
            } catch (Throwable $error) {
                $this->db->transRollback();
                throw $error;
            }
        } finally {
            $this->releaseLock();
        }

        $this->sendMagicLink($user->email, $user, $token);
    }

    /** @return array{string, Time} */
    private function replaceLink(object $user): array
    {
        helper('text');
        $token = random_string('crypto', 20);
        $expires = Time::now()->addSeconds(setting('Auth.magicLinkLifetime'));
        $identityModel = model(UserIdentityModel::class);
        $identityModel->deleteIdentitiesByType($user, Session::ID_TYPE_MAGIC_LINK);
        if ($identityModel->insert([
            'user_id' => (int) $user->id,
            'type' => Session::ID_TYPE_MAGIC_LINK,
            'secret' => $token,
            'expires' => $expires,
        ]) === false) {
            throw new ApiException('OWNER_INVITATION_FAILED', 'The Owner access link could not be prepared.', 500);
        }

        return [$token, $expires];
    }

    private function sendMagicLink(string $recipient, object $user, string $token): bool
    {
        try {
            helper('email');
            $request = service('request');
            $message = view(setting('Auth.views')['magic-link-email'], [
                'token' => $token,
                'user' => $user,
                'ipAddress' => $request->getIPAddress(),
                'userAgent' => (string) $request->getUserAgent(),
                'date' => Time::now()->toDateTimeString(),
            ], ['debug' => false]);

            $email = emailer(['mailType' => 'html'])
                ->setFrom(setting('Email.fromEmail'), setting('Email.fromName') ?? '');
            $email->setTo($recipient);
            $email->setSubject(lang('Auth.magicLinkSubject'));
            $email->setMessage($message);

            $sent = $email->send(false);
            $email->clear();
            if ($sent === false) {
                log_message('error', 'owner_access_email_failed {request_id}', [
                    'request_id' => service('requestContext')->requestId(),
                ]);
                return false;
            }
            return true;
        } catch (Throwable $exception) {
            log_message('error', 'owner_access_email_failed {request_id} {exception_class}', [
                'request_id' => service('requestContext')->requestId(),
                'exception_class' => $exception::class,
            ]);
            return false;
        }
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
