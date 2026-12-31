<?php

declare(strict_types=1);

namespace App\Filters;

use App\Libraries\Http\ApiResponse;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use App\Libraries\Http\RequestPath;
use Config\Services;

final class SensitiveRateLimitFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null): ?ResponseInterface
    {
        $path = RequestPath::normalized($request);
        $isAuditQuery = str_contains($path, '/audit-events');
        $isReportQuery = str_starts_with($path, '/api/v1/shop/reports/');
        $method = strtoupper($request->getMethod());
        $platformRead = in_array($method, ['GET', 'HEAD'], true)
            && str_starts_with($path, '/api/v1/platform/')
            && ! $isAuditQuery;
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && ! $isAuditQuery && ! $isReportQuery && ! $platformRead) {
            return null;
        }

        // Share one browsing budget across resource IDs, separate from writes and Audit.
        [$capacity, $seconds] = $platformRead ? [60, 60] : $this->limitFor($path);
        $identity = auth()->id() ?? $request->getIPAddress();
        $bucket = $platformRead ? 'platform:read' : $this->bucketFor($path);
        $key = hash('sha256', $identity . '|' . $bucket);

        if (service('throttler')->check($key, $capacity, $seconds)) {
            return null;
        }

        $retryAfter = service('throttler')->getTokenTime();
        if (RequestPath::isApi($request)) {
            return ApiResponse::error(
                Services::response()->setHeader('Retry-After', (string) $retryAfter),
                'RATE_LIMITED',
                'Too many attempts. Please wait and try again.',
                Services::requestContext()->requestId(),
                429,
            );
        }

        return Services::response()
            ->setStatusCode(429)
            ->setHeader('Retry-After', (string) $retryAfter)
            ->setBody(view('auth/rate_limited', ['retryAfter' => $retryAfter]));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): void
    {
    }

    /** @return array{int, int} */
    private function limitFor(string $path): array
    {
        if (in_array($path, ['/api/v1/shop/sync/count-upload', '/api/v1/shop/sync/resolve', '/api/v1/shop/sync/push', '/api/v1/shop/sync/outcome'], true)) {
            return [30, 60];
        }
        if (in_array($path, ['/api/v1/shop/sync/count-plan', '/api/v1/shop/sync/count-hold', '/api/v1/shop/sync/count-sheet', '/api/v1/shop/sync/check-work', '/api/v1/shop/sync/progress', '/api/v1/shop/sync/exceptions', '/api/v1/shop/sync/bootstrap', '/api/v1/shop/sync/pull', '/api/v1/shop/sync/acknowledge'], true)) {
            return [60, 60];
        }
        if (in_array($path, ['/api/v1/shop/sync/provision', '/api/v1/shop/sync/renew'], true)) {
            return [5, 300];
        }
        if (str_contains($path, 'magic-link')) {
            return [3, 900];
        }

        if (str_contains($path, 'auth/a/') || str_contains($path, '/mfa/')) {
            return [6, 900];
        }

        if (str_starts_with($path, '/api/v1/platform/')) {
            if (str_contains($path, '/audit-events')) {
                return [30, 60];
            }

            return [20, 60];
        }

        if (str_contains($path, '/shop/audit-events')) {
            return [60, 60];
        }

        if (str_starts_with($path, '/api/v1/shop/reports/')) {
            return [20, 60];
        }

        if (str_contains($path, '/reset-password')) {
            return [5, 300];
        }

        if (preg_match('#^/api/v1/shop/(cash|stock|full)-controls(?:/|$)#', $path) === 1) {
            return [30, 60];
        }

        if (str_starts_with($path, '/api/v1/shop/devices')) {
            return [20, 60];
        }

        if (str_starts_with($path, '/api/v1/shop/staff')) {
            return [20, 60];
        }

        return [5, 300];
    }

    private function bucketFor(string $path): string
    {
        if (in_array($path, ['/api/v1/shop/sync/count-upload', '/api/v1/shop/sync/resolve', '/api/v1/shop/sync/push', '/api/v1/shop/sync/outcome'], true)) {
            return '/api/v1/shop/sync/exchange';
        }
        if (in_array($path, ['/api/v1/shop/sync/count-plan', '/api/v1/shop/sync/count-hold', '/api/v1/shop/sync/count-sheet', '/api/v1/shop/sync/check-work', '/api/v1/shop/sync/progress', '/api/v1/shop/sync/exceptions', '/api/v1/shop/sync/bootstrap', '/api/v1/shop/sync/pull', '/api/v1/shop/sync/acknowledge'], true)) {
            return '/api/v1/shop/sync/download';
        }
        if (in_array($path, ['/api/v1/shop/sync/provision', '/api/v1/shop/sync/renew'], true)) {
            return '/api/v1/shop/sync/provision';
        }
        // Exhausting the read budget must not prevent leaving a support review.
        if ($path === '/api/v1/platform/audit-events/support/exit') {
            return $path;
        }
        if (str_contains($path, '/platform/audit-events')) {
            return '/api/v1/platform/audit-events';
        }

        if (str_contains($path, '/shop/audit-events')) {
            return '/api/v1/shop/audit-events';
        }

        if (str_starts_with($path, '/api/v1/shop/reports/')) {
            return '/api/v1/shop/reports';
        }

        if (str_starts_with($path, '/api/v1/shop/devices')) {
            return '/api/v1/shop/devices';
        }

        if (preg_match('#^/api/v1/shop/(cash|stock|full)-controls(?:/|$)#', $path) === 1) {
            return '/api/v1/shop/cash-controls';
        }

        return $path;
    }
}
