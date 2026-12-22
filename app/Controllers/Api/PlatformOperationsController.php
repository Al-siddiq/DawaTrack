<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\ApiException;
use App\Libraries\Http\ApiResponse;
use App\Modules\Subscription\Application\SubscriptionService;
use App\Modules\Platform\Application\PlatformDashboardQuery;
use App\Modules\TenantShop\Application\PlatformLifecycleService;
use App\Modules\Platform\Application\PlatformTenantDetailQuery;
use App\Modules\Platform\Application\PlatformTenantDirectoryQuery;
use App\Modules\Device\Application\DeviceService;
use App\Modules\Platform\Application\PlatformAccessQuery;
use App\Modules\Sales\Application\CommercialAccess;
use Config\Services;
use DomainException;
use Throwable;

final class PlatformOperationsController extends BaseController
{
    public function dashboard()
    {
        return $this->run(fn () => $this->ok((new PlatformDashboardQuery(db_connect()))->summary()));
    }

    public function tenants()
    {
        return $this->run(fn () => $this->ok((new PlatformTenantDirectoryQuery(db_connect()))->search($this->request->getGet())));
    }

    public function tenantDetail(string $tenantPublicId)
    {
        return $this->run(fn () => $this->ok((new PlatformTenantDetailQuery(db_connect()))->find($tenantPublicId, auth()->user()->can('platform.tenants'))));
    }

    public function ownerInvitation(string $tenant)
    {
        return $this->run(function () use ($tenant) {
            $input = $this->request->getJSON(true) ?? [];
            return $this->ok(service('ownerInvitationService')->issueForTenant(
                $tenant,
                (is_string($input['current_owner_membership_public_id'] ?? null) ? $input['current_owner_membership_public_id'] : ''),
                (int) auth()->id(),
                (is_string($input['reason'] ?? null) ? $input['reason'] : ''),
            ));
        });
    }

    public function ownerRecovery(string $tenant)
    {
        return $this->run(function () use ($tenant) {
            $input = $this->request->getJSON(true) ?? [];
            return $this->ok(service('ownerInvitationService')->issueForTenant(
                $tenant,
                (is_string($input['current_owner_membership_public_id'] ?? null) ? $input['current_owner_membership_public_id'] : ''),
                (int) auth()->id(),
                (is_string($input['reason'] ?? null) ? $input['reason'] : ''),
                true,
            ));
        });
    }

    public function ownerReassign(string $tenant)
    {
        return $this->run(function () use ($tenant) {
            $input = $this->request->getJSON(true) ?? [];
            $result = service('ownerLifecycleService')->reassign(
                $tenant,
                (is_string($input['current_owner_membership_public_id'] ?? null) ? $input['current_owner_membership_public_id'] : ''),
                (is_string($input['target_email'] ?? null) ? $input['target_email'] : ''),
                (int) auth()->id(),
                (is_string($input['reason'] ?? null) ? $input['reason'] : ''),
                (($input['confirmed'] ?? null) === true),
                is_string($input['target_name'] ?? null) ? $input['target_name'] : '',
            );
            $membershipPublicId = $result['owner_membership_public_id'];
            try {
                $access = service('ownerInvitationService')->issueForMembership(
                    $membershipPublicId,
                    (int) auth()->id(),
                    (string) ($input['reason'] ?? 'Primary Owner reassignment access handover.'),
                    transfer: true,
                );
                $result['new_owner_access_delivery_status'] = $access['delivery_status'];
            } catch (Throwable $deliveryFailure) {
                log_message('error', 'owner_reassignment_access_email_failed {request_id} {exception_class}', [
                    'request_id' => Services::requestContext()->requestId(),
                    'exception_class' => $deliveryFailure::class,
                ]);
                $result['new_owner_access_delivery_status'] = 'FAILED';
            }
            return $this->ok($result);
        });
    }

    public function subscriptionState(string $tenant)
    {
        return $this->run(fn () => $this->ok((new SubscriptionService(db_connect(), Services::auditService()))->state(
            $tenant,
            $this->request->getGet(),
        )));
    }

    public function previewSubscription(string $tenant)
    {
        return $this->run(fn () => $this->ok((new SubscriptionService(db_connect(), Services::auditService()))->preview(
            $tenant,
            (int) auth()->id(),
            $this->request->getJSON(true) ?? [],
        )));
    }

    public function subscription(string $tenant)
    {
        return $this->run(fn () => $this->ok((new SubscriptionService(db_connect(), Services::auditService()))->create(
            $tenant,
            (int) auth()->id(),
            $this->request->getJSON(true) ?? [],
        )));
    }

    public function accessReview(string $tenant)
    {
        return $this->run(fn () => $this->ok(
            (new PlatformAccessQuery(db_connect()))->find($tenant, $this->request->getGet()),
        ));
    }

    public function revokeDevice(string $tenant, string $device)
    {
        return $this->run(function () use ($tenant, $device) {
            $db = db_connect();
            $audit = Services::auditService();
            $service = new DeviceService($db, new CommercialAccess($db, $audit), $audit, Services::changeSequenceService());
            return $this->ok($service->platformRevoke($tenant, $device, (int) auth()->id(), $this->accessInput()));
        });
    }

    private function accessInput(): array
    {
        try {
            $input = $this->request->getJSON();
        } catch (\CodeIgniter\HTTP\Exceptions\HTTPException) {
            $input = null;
        }
        if (!is_object($input)) {
            throw new ApiException('VALIDATION_FAILED', 'Submit the reviewed action as a JSON object.', 422);
        }
        return (array) $input;
    }

    public function tenantLifecycle(string $tenant, string $action)
    {
        return $this->run(function () use ($tenant, $action) {
            (new PlatformLifecycleService(db_connect(), Services::auditService()))->tenant(
                $tenant,
                $action,
                (int) auth()->id(),
                $this->accessInput(),
            );
            return $this->ok();
        });
    }

    public function shopLifecycle(string $shop, string $action)
    {
        return $this->run(function () use ($shop, $action) {
            (new PlatformLifecycleService(db_connect(), Services::auditService()))->shop(
                $shop,
                $action,
                (int) auth()->id(),
                $this->accessInput(),
            );
            return $this->ok();
        });
    }

    private function ok(array $data = [], int $status = 200)
    {
        return ApiResponse::success($this->response, $data, Services::requestContext()->requestId(), $status);
    }

    private function run(callable $operation)
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        try {
            return $operation();
        } catch (ApiException $exception) {
            return ApiResponse::error(
                $this->response,
                $exception->errorCode,
                $exception->getMessage(),
                Services::requestContext()->requestId(),
                $exception->status,
                $exception->details,
            );
        } catch (DomainException $exception) {
            return ApiResponse::error(
                $this->response,
                'CONFLICT',
                $exception->getMessage(),
                Services::requestContext()->requestId(),
                409,
            );
        } catch (Throwable $exception) {
            log_message('error', 'platform.operation_failed {request_id} {class}', [
                'request_id' => Services::requestContext()->requestId(),
                'class' => $exception::class,
            ]);
            return ApiResponse::error(
                $this->response,
                'REQUEST_FAILED',
                'The operation could not be completed.',
                Services::requestContext()->requestId(),
                500,
            );
        }
    }
}
