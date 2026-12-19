<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

$appsPortal = parse_url(env('APPS_PORTAL_ORIGIN', 'https://apps.marianialessandro.com'));
$appsHost = ($appsPortal['host'] ?? '').(isset($appsPortal['port']) ? ':'.$appsPortal['port'] : '');

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. The blog and apps frontends intentionally share
    | the same first-party Laravel session while remaining separate projects.
    |
    */

    'stateful' => array_values(array_unique(array_filter([
        ...explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
            '%s,%s',
            'localhost,localhost:5175,localhost:5176,127.0.0.1:5175,127.0.0.1:5176,blog.marianialessandro.com',
            Sanctum::currentApplicationUrlWithPort(),
        ))),
        $appsHost,
    ]))),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    */

    'expiration' => 480,

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
