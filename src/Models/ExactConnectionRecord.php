<?php

declare(strict_types=1);

namespace Fridzema\Exact\Models;

use Carbon\CarbonImmutable;
use Fridzema\Exact\Models\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Model;

/**
 * Stored state of one Exact connection. Tokens are encrypted with APP_KEY.
 *
 * @property int $id
 * @property string $name
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $connected_at
 * @property CarbonImmutable|null $refreshed_at
 * @property CarbonImmutable|null $disconnected_at
 * @property string|null $last_error
 */
final class ExactConnectionRecord extends Model
{
    protected $table = 'exact_connections';

    protected $guarded = ['id'];

    public function getConnectionName(): ?string
    {
        $connection = config('exact.database_connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    protected $hidden = ['access_token', 'refresh_token'];

    /**
     * @return array<string, class-string|string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => UtcDateTime::class,
            'connected_at' => UtcDateTime::class,
            'refreshed_at' => UtcDateTime::class,
            'disconnected_at' => UtcDateTime::class,
        ];
    }
}
