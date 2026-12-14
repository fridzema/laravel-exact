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
     * - require_allowed_divisions: when true, an empty allowed_divisions refuses every
     *   division instead of allowing all of them.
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
            'require_allowed_divisions' => env('EXACT_REQUIRE_ALLOWED_DIVISIONS', false),
        ],
    ],

    /*
     * Where tokens are stored. The default keeps them encrypted in the exact_connections
     * table. Any class implementing Fridzema\Exact\Tokens\TokenRepository works.
     */
    'token_repository' => EloquentTokenRepository::class,

    /*
     * The database connection of the exact_connections table. Null uses the application's
     * default connection. Set a dedicated connection to keep token writes out of the
     * transactions of your own code: a rollback there then cannot undo a refreshed pair.
     * The connection must be a writer; token reads always use its write PDO. Migrate with
     * the same value set.
     */
    'database_connection' => env('EXACT_DB_CONNECTION'),

    /*
     * The cache store that holds the OAuth states, the token refresh lock and the rate-limit
     * counters. Every web and queue process must share it: redis, database or memcached.
     * A file store only works on a single server; the array store only in tests. Null uses
     * the default store.
     */
    'lock_store' => env('EXACT_LOCK_STORE'),

    /*
     * Seconds before a request to Exact times out.
     */
    'timeout' => 30,

    /*
     * Exact forbids parallel calls. With this on, the requests of one Exact app run one at
     * a time across every web and queue process, using a lock in the lock_store. A request
     * waits up to request_wait seconds for its turn before it fails without being sent.
     */
    'sequential_requests' => env('EXACT_SEQUENTIAL_REQUESTS', true),

    'request_wait' => 60,

    /*
     * Exact pads some codes with spaces up to their field width: VAT code 20 comes back as
     * "20 ". With this on, get(), lazy(), post() and put() remove the trailing spaces of every
     * field named Code or ending in Code (VATCode, ItemCode, ...), in expanded rows too.
     * Picqer models are not changed.
     */
    'trim_codes' => env('EXACT_TRIM_CODES', true),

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
