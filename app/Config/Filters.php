<?php

namespace Config;

use CodeIgniter\Config\Filters as BaseFilters;
use CodeIgniter\Filters\CSRF;
use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\Filters\Honeypot;
use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\Filters\PageCache;
use CodeIgniter\Filters\PerformanceMetrics;
use CodeIgniter\Filters\SecureHeaders;

class Filters extends BaseFilters
{
    /**
     * Configures aliases for Filter classes.
     *
     * @var array<string, class-string|list<class-string>>
     */
    public array $aliases = [
        'csrf'          => CSRF::class,
        'toolbar'       => DebugToolbar::class,
        'honeypot'      => Honeypot::class,
        'invalidchars'  => InvalidChars::class,
        'secureheaders' => SecureHeaders::class,
        'pagecache'     => PageCache::class,
        'performance'   => PerformanceMetrics::class,

        // Custom API Filters
        'cors'          => \App\Filters\CorsFilter::class,
        'security'      => \App\Filters\SecurityHeadersFilter::class,
        'throttle'      => \App\Filters\ThrottleFilter::class,
        'forcehttps'    => \App\Filters\ForceHttpsFilter::class,
        'auth'          => \App\Filters\AuthFilter::class,
        'role'          => \App\Filters\RoleFilter::class,
        'requestid'     => \App\Filters\RequestIdFilter::class,
        'slowlog'       => \App\Filters\SlowRequestFilter::class,
        'maintenance'   => \App\Filters\MaintenanceFilter::class,
        'catalogbump'   => \App\Filters\CatalogCacheBump::class,
    ];

    /**
     * List of special required filters.
     *
     * @var array{before: list<string>, after: list<string>}
     */
    public array $required = [
        'before' => [
            'requestid',
            'cors',
        ],
        'after' => [
            'requestid',
            'cors',
        ],
    ];

    /**
     * List of filter aliases that are always applied before and after every request.
     *
     * @var array{
     *     before: array<string, array{except: list<string>|string}>|list<string>,
     *     after: array<string, array{except: list<string>|string}>|list<string>
     * }
     */
    public array $globals = [
        'before' => [
            'maintenance',
            'security',
            'forcehttps',
            'throttle:120,60,global',
        ],
        'after' => [
            'security',
            'slowlog',
        ],
    ];

    /**
     * List of filter aliases that works on a particular HTTP method.
     *
     * @var array<string, list<string>>
     */
    public array $methods = [];

    /**
     * List of filter aliases that should run on any before or after URI patterns.
     *
     * @var array<string, array<string, list<string>>>
     */
    public array $filters = [
        // a successful admin write or a new order drops the server catalog cache (App\Libraries\CatalogCache)
        'catalogbump' => ['after' => ['api/v1/admin/*', 'api/v1/orders', 'api/v1/orders/*', 'api/v1/internal/*']],
    ];
}
