<?php

declare(strict_types=1);

namespace Fridzema\Exact\Models\Casts;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Stores an instant as a UTC wall clock in the date format of the model's connection,
 * whatever the application timezone is.
 *
 * @internal
 *
 * @implements CastsAttributes<CarbonImmutable, CarbonInterface>
 */
final class UtcDateTime implements CastsAttributes
{
    /** A date assigned to the model is read back through get(), as a UTC CarbonImmutable. */
    public bool $withoutObjectCaching = true;

    /**
     * A value in the connection's date format, or any other without an offset, is a UTC
     * wall clock; a value with an explicit offset keeps its instant. Both come back in UTC.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new UnexpectedValueException("The {$key} attribute is not stored as a date string.");
        }

        try {
            $date = CarbonImmutable::createFromFormat($model->getDateFormat(), $value, 'UTC');
        } catch (InvalidArgumentException) {
            $date = null;
        }

        return ($date ?? CarbonImmutable::parse($value, 'UTC'))->utc();
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        // A copy: a mutable date the caller passed keeps its own timezone.
        return CarbonImmutable::instance($value)->utc()->format($model->getDateFormat());
    }
}
