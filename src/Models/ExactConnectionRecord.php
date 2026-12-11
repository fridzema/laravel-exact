<?php

declare(strict_types=1);

namespace Fridzema\Exact\Models;

use Carbon\CarbonImmutable;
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

    protected $hidden = ['access_token', 'refresh_token'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'connected_at' => 'immutable_datetime',
            'refreshed_at' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
        ];
    }
}
