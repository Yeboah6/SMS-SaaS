<?php

$platformDomain = strtolower(trim((string) env('PLATFORM_DOMAIN', 'platform.test')));
$adminSubdomain = strtolower(trim((string) env('PLATFORM_ADMIN_SUBDOMAIN', 'admin')));
$schoolSuffix = strtolower(trim((string) (env('SCHOOL_DOMAIN_SUFFIX') ?: $platformDomain)));

$extraCentralHosts = array_values(array_filter(array_map(
    fn (string $host): string => strtolower(trim($host)),
    explode(',', (string) env('CENTRAL_HOSTS', '')),
)));

return [
    /*
     * The central SaaS platform. Hosts listed here never resolve to a school.
     * PLATFORM_DOMAIN is the apex (platform.test) and PLATFORM_ADMIN_SUBDOMAIN the operator console (admin.platform.test).
     */
    'platform_domain' => $platformDomain,
    'admin_host' => $adminSubdomain.'.'.$platformDomain,
    'central_hosts' => array_values(array_unique([$platformDomain, $adminSubdomain.'.'.$platformDomain, ...$extraCentralHosts])),

    /*
     * School subdomains are issued under this suffix: <slug>.<suffix>. Defaults to the platform domain.
     */
    'school_domain_suffix' => $schoolSuffix,

    /*
     * Labels that can never be used as a school subdomain, even if a row exists.
     */
    'reserved_subdomains' => [
        'admin', 'www', 'api', 'app', 'auth', 'login', 'mail', 'smtp', 'imap', 'ftp', 'ns1', 'ns2', 'cdn', 'static', 'assets',
        'status', 'support', 'help', 'billing', 'dashboard', 'portal', 'platform', 'staging', 'test', 'dev', 'demo', 'root', 'sms',
    ],

    /*
     * Comma separated proxies trusted for X-Forwarded-For/Port/Proto, or "*". X-Forwarded-Host is never trusted.
     */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    'storage' => [
        'disk' => env('SCHOOL_STORAGE_DISK', 'local'),
        'logo_disk' => env('SCHOOL_LOGO_DISK', 'public'),
    ],
];
