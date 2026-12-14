<?php

declare(strict_types=1);

namespace Fridzema\Exact\Models\Casts;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores an instant as a UTC wall clock string, whatever the application timezone is.
 *
 * @implements CastsAttributes<CarbonImmutable, CarbonInterface>
 */
final class UtcDateTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        assert(is_string($value));

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, 'UTC');
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value->setTimezone('UTC')->format('Y-m-d H:i:s');
    }
}
