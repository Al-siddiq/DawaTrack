<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use App\Exceptions\ApiException;
use App\Libraries\Http\ApiResponse;
use App\Modules\Audit\Application\AuditQuery;
use App\Modules\Audit\Application\AuditQueryService;
use App\Modules\Audit\Application\SupportAuditAccessService;
use App\Modules\Audit\Domain\AuditPage;
use App\Modules\TenantShop\Infrastructure\ShopContext;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Log\Handlers\FileHandler;
use Config\Services;
use Throwable;

final class AuditController extends BaseController
{
    public function ownerIndex(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $context = $this->ownerContext();
            $query = AuditQuery::from($this->request->getGet());
            $page = $this->queryService()->ownerPage($context->tenantId, $context->shopId, $query);

            return $this->page($page);
        });
    }

    public function ownerDetail(string $publicId): ResponseInterface
    {
        return $this->run(function () use ($publicId): ResponseInterface {
            $context = $this->ownerContext();
            $event = $this->queryService()->ownerDetail($context->tenantId, $context->shopId, $publicId);

            return $this->ok($event);
        });
    }

    public function platformIndex(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $query = AuditQuery::from($this->request->getGet());

            $this->recordRead('platform.list');
            return $this->page($this->queryService()->platformPage($query));
        });
    }

    public function platformDetail(string $publicId): ResponseInterface
    {
        return $this->run(function () use ($publicId) {
            $this->recordRead('platform.detail');
            return $this->ok($this->queryService()->platformDetail($publicId));
        });
    }

    public function supportQuery(): ResponseInterface
    {
        return $this->run(function () {
            $input = $this->jsonInput();
            $query = AuditQuery::from($this->filters($input));
            $access = $this->supportAccess($input, true);
            $this->recordRead('support.list', $access);
            $page = $this->queryService()->supportPage($access['tenant_id'], $access['shop_id'], $query);

            return $this->ok([
                'support' => $this->safeSupport($access),
                'events' => $page->events,
                'next_cursor' => $page->nextCursor,
            ]);
        });
    }

    public function supportDetail(string $publicId): ResponseInterface
    {
        return $this->run(function () use ($publicId) {
            $input = $this->jsonInput();
            $access = $this->supportAccess($input, false);
            $this->recordRead('support.detail', $access);
            $event = $this->queryService()->supportDetail(
                $access['tenant_id'],
                $access['shop_id'],
                $publicId,
            );

            return $this->ok(['support' => $this->safeSupport($access), 'event' => $event]);
        });
    }

    private function ownerContext(): ShopContext
    {
        $context = ShopContext::resolve(db_connect(), (int) auth()->id(), $this->request->getServer('HTTP_HOST') ?? '');
        $context->requireOwner();
        return $context;
    }

    /** @return array<string, mixed> */
    private function jsonInput(): array
    {
        try {
            $input = $this->request->getJSON();
        } catch (\CodeIgniter\HTTP\Exceptions\HTTPException) {
            $input = null;
        }
        if (!is_object($input)) {
            throw new ApiException('AUDIT_FILTER_INVALID', 'Use a valid JSON Audit request.', 422);
        }

        return (array) $input;
    }

    /** @param array<string, mixed> $input */
    private function filters(array $input): array
    {
        $filters = $input['filters'] ?? new \stdClass();
        if (!is_object($filters)) {
            throw new ApiException('AUDIT_FILTER_INVALID', 'Audit filters must be an object.', 422);
        }

        return (array) $filters;
    }

    private function supportService(): SupportAuditAccessService
    {
        return new SupportAuditAccessService(db_connect(), Services::auditService(), session(),
            Services::platformMfa()->expiresAt((int) auth()->id()));
    }

    public function supportExit(): ResponseInterface
    {
        return $this->run(function () {
            $input = $this->jsonInput();
            if (array_keys($input) !== ['access_id'] || !is_string($input['access_id'])) {
                throw new ApiException('SUPPORT_SCOPE_INVALID', 'Choose the current support review.', 422);
            }
            $this->supportService()->leave((int) auth()->id(), $input['access_id']);
            return $this->ok(['closed' => true]);
        });
    }

    private function supportAccess(array $input, bool $list): array
    {
        $resume = array_key_exists('access_id', $input);
        $keys = $resume ? ['access_id'] : ['tenant_public_id', 'shop_public_id', 'reason'];
        $allowed = $list ? [...$keys, 'filters'] : $keys;
        if ((!$list && !$resume) || array_diff(array_keys($input), $allowed)
            || array_diff($keys, array_keys(array_filter($input, 'is_string')))) {
            throw new ApiException('SUPPORT_SCOPE_INVALID', 'Select one shop or use the current support review.', 422);
        }
        $service = $this->supportService();
        if ($resume) {
            return $service->resume((int) auth()->id(), $input['access_id']);
        }

        return $service->establish((int) auth()->id(), $input['tenant_public_id'], $input['shop_public_id'], $input['reason']);
    }

    /** Separate operational trace. Routine reads never add business or Audit rows. */
    private function recordRead(string $operation, ?array $access = null): void
    {
        $entry = [
            'operation' => $operation, 'request_id' => Services::requestContext()->requestId(),
            'actor' => hash('sha256', 'audit:' . auth()->id()),
            'entry' => $access ? hash('sha256', $access['access_id']) : null,
        ];
        $handler = new FileHandler(['fileExtension' => 'audit-reads.log', 'filePermissions' => 0600]);
        if (!$handler->handle('info', json_encode($entry, JSON_THROW_ON_ERROR))) {
            throw new ApiException('AUDIT_TRACE_UNAVAILABLE', 'Activity records are temporarily unavailable.', 503);
        }
    }

    private function safeSupport(array $access): array
    {
        if ($access['expires'] <= time()) {
            throw new ApiException('SUPPORT_SCOPE_INVALID', 'Support access expired. Start a new review.', 403);
        }
        return [
            'access_id' => $access['access_id'],
            'tenant_public_id' => $access['tenant_public_id'],
            'shop_public_id' => $access['shop_public_id'],
            'tenant_name' => $access['tenant_name'],
            'shop_name' => $access['shop_name'],
            'operator' => auth()->user()->username ?: 'Signed-in administrator',
            'purpose' => $access['purpose'],
            'expires_at' => gmdate('c', $access['expires']),
            'remaining_seconds' => max(0, $access['expires'] - time()),
        ];
    }

    private function queryService(): AuditQueryService
    {
        return new AuditQueryService(db_connect());
    }

    private function page(AuditPage $page): ResponseInterface
    {
        return $this->ok([
            'events' => $page->events,
            'next_cursor' => $page->nextCursor,
        ]);
    }

    private function ok(array $data): ResponseInterface
    {
        return ApiResponse::success(
            $this->response,
            $data,
            Services::requestContext()->requestId(),
        );
    }

    private function run(callable $operation): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'no-store, private');
        try {
            return $operation();
        } catch (ApiException $exception) {
            if (in_array($exception->status, [403, 404], true)) {
                log_message('error', 'audit.read_denied {request_id} {code} {actor}', [
                    'request_id' => Services::requestContext()->requestId(), 'code' => $exception->errorCode,
                    'actor' => hash('sha256', 'audit:' . auth()->id()),
                ]);
            }
            return ApiResponse::error(
                $this->response,
                $exception->errorCode,
                $exception->getMessage(),
                Services::requestContext()->requestId(),
                $exception->status,
                $exception->details,
            );
        } catch (Throwable $exception) {
            log_message('error', 'audit.query_failed {request_id} {class}', [
                'request_id' => Services::requestContext()->requestId(),
                'class' => $exception::class,
            ]);

            return ApiResponse::error(
                $this->response,
                'REQUEST_FAILED',
                'The Audit request could not be completed.',
                Services::requestContext()->requestId(),
                500,
            );
        }
    }
}
