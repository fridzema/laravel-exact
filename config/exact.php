<?php

declare(strict_types=1);

use Fridzema\Exact\Tokens\EloquentTokenRepository;

return [

    /*
     * The connection Exact::connection() uses when you pass no name.
     */
    'default' => env('EXACT_CONNECTION', 'default'),

    /*
     * One entry per Exact app registration. A connection holds one token pair and can
     * reach every division the connected Exact user may access.
     *
     * - division: the division used when you do not call ->division().
     * - allowed_divisions: when not empty, any other division is refused before a request
     *   is sent. Use it to keep a test environment away from a production administration.
     */
    'connections' => [
        'default' => [
            'base_url' => env('EXACT_BASE_URL', 'https://start.exactonline.nl'),
            'client_id' => env('EXACT_CLIENT_ID'),
            'client_secret' => env('EXACT_CLIENT_SECRET'),
            'redirect_uri' => env('EXACT_REDIRECT_URI'),
            'division' => env('EXACT_DIVISION'),
            'allowed_divisions' => array_values(array_filter(
                array_map('trim', explode(',', (string) env('EXACT_ALLOWED_DIVISIONS', ''))),
                static fn (string $division): bool => $division !== '',
            )),
        ],
    ],

    /*
     * Where tokens are stored. The default keeps them encrypted in the exact_connections
     * table. Any class implementing Fridzema\Exact\Tokens\TokenRepository works.
     */
    'token_repository' => EloquentTokenRepository::class,

    /*
     * The cache store that holds the token refresh lock and the rate-limit counters. It must
     * support atomic locks (redis, database, file, array...). Null uses the default store.
     */
    'lock_store' => env('EXACT_LOCK_STORE'),

    /*
     * Seconds before a request to Exact times out.
     */
    'timeout' => 30,

    'routes' => [
        'prefix' => 'exact',

        /*
         * Middleware for the OAuth callback. The callback only accepts a valid one-time state.
         */
        'middleware' => ['web'],

        /*
         * Optional route that starts a connection from the browser. Off by default; the
         * exact:connect command works without it. When enabled, the user also needs the
         * Gate ability below.
         */
        'connect' => [
            'enabled' => false,
            'middleware' => ['web', 'auth'],
            'ability' => 'manage-exact',
        ],

        /*
         * Where the callback redirects after connecting. Null shows a plain text page.
         */
        'after_connect_redirect' => null,
    ],

];
