<?php

declare(strict_types=1);

namespace Config;

use App\Filters\RequestContextFilter;
use App\Filters\SecurityHeadersFilter;
use App\Filters\AuthenticatedFilter;
use App\Filters\PlatformAdminFilter;
use App\Filters\PlatformAdminIdentityFilter;
use App\Filters\SensitiveRateLimitFilter;
use App\Filters\SessionSecurityFilter;
use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\Cors;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\ForceHTTPS;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;
use CodeIgniter\Shield\Filters\ForcePasswordResetFilter;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes to
     * make reading things nicer and simpler.
     *
     * @var array<string, class-string|list<class-string>>
     *
     * [filter_name => classname]
     * or [filter_name => [classname1, classname2, ...]]
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'cors'          => Cors::class,
        'forcehttps'    => ForceHTTPS::class,
        'pagecache'     => PageCache::class,
        'performance'    => PerformanceMetrics::class,
        'requestContext'  => RequestContextFilter::class,
        'securityHeaders' => SecurityHeadersFilter::class,
        'authenticated'   => AuthenticatedFilter::class,
        'platformAdmin'  => PlatformAdminFilter::class,
        'platformAdminIdentity' => PlatformAdminIdentityFilter::class,
        'sensitiveThrottle' => SensitiveRateLimitFilter::class,
        'sessionSecurity' => SessionSecurityFilter::class,
        'force-reset' => ForcePasswordResetFilter::class,
    ];

    /**
     * List of special required filters.
     *
     * The filters listed here are special. They are applied before and after
     * other kinds of filters, and always applied even if a route does not exist.
     *
     * Filters set by default provide framework functionality. If removed,
     * those functions will no longer work.
     *
     * @see https://codeigniter.com/user_guide/incoming/filters.html#provided-filters
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'requestContext',
            'sessionSecurity',
            'csrf',
            'forcehttps', // Force Global Secure Requests
            'pagecache',  // Web Page Caching
        ],
        'after' => [
            'sessionSecurity',
            'pagecache',   // Web Page Caching
            'performance', // Performance Metrics
            'requestContext',
            'securityHeaders',
            //'toolbar',     // Debug Toolbar
        ],
    ];

    /**
     * List of filter aliases that are always
     * applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            'force-reset' => [
                'except' => [
                    'login',
                    'login/*',
                    'auth/a/*',
                    'change-password',
                    'owner/activate',
                    'logout',
                    'platform-admin/login',
                    'platform-admin/mfa',
                    'platform-admin/mfa/*',
                ],
            ],

            // 'honeypot',
            // 'invalidchars',
        ],
        'after' => [
            // 'honeypot',
            // 'secureheaders',
        ],
    ];

    /**
     * List of filter aliases that works on a
     * particular HTTP method (GET, POST, etc.).
     *
     * Example:
     * 'POST' => ['foo', 'bar']
     *
     * If you use this, you should disable auto-routing because auto-routing
     * permits any HTTP method to access a controller. Accessing the controller
     * with a method you don't expect could bypass the filter.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any
     * before or after URI patterns.
     *
     * Example:
     * 'isLoggedIn' => ['before' => ['account/*', 'profiles/*']]
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        'sensitiveThrottle' => [
            'before' => [
                'login',
                'login/*',
                'auth/a/*',
                'platform-admin/mfa/*',
                'api/v1/platform/*',
                'api/v1/shop/stock-controls',
                'api/v1/shop/stock-controls/*',
                'api/v1/shop/full-controls',
                'api/v1/shop/full-controls/*',
                'api/v1/shop/cash-controls',
                'api/v1/shop/cash-controls/*',
                'api/v1/shop/sync/*',
                'api/v1/shop/devices',
                'api/v1/shop/devices/*',
                'api/v1/shop/staff',
                'api/v1/shop/staff/*',
                'api/v1/shop/audit-events',
                'api/v1/shop/audit-events/*',
                'api/v1/shop/reports/*',
            ],
        ],
    ];
}
