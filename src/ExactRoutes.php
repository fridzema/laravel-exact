<?php

declare(strict_types=1);

namespace Fridzema\Exact;

use Fridzema\Exact\Http\Controllers\CallbackController;
use Fridzema\Exact\Http\Controllers\ConnectController;
use Illuminate\Support\Facades\Route;

/**
 * Registers the OAuth routes. The callback is always registered; the browser start route
 * only when exact.routes.connect.enabled is true.
 */
final class ExactRoutes
{
    public static function register(): void
    {
        $prefix = config('exact.routes.prefix');
        $prefix = is_string($prefix) ? $prefix : 'exact';

        Route::middleware(self::middleware('exact.routes.middleware', ['web']))
            ->prefix($prefix)
            ->group(static function (): void {
                Route::get('callback/{connection}', CallbackController::class)->name('exact.callback');
            });

        if (config('exact.routes.connect.enabled') === true) {
            Route::middleware(self::middleware('exact.routes.connect.middleware', ['web', 'auth']))
                ->prefix($prefix)
                ->group(static function (): void {
                    Route::get('connect/{connection}', ConnectController::class)->name('exact.connect');
                });
        }
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function middleware(string $key, array $default): array
    {
        $middleware = config($key);

        return is_array($middleware) ? array_values(array_filter($middleware, 'is_string')) : $default;
    }
}
