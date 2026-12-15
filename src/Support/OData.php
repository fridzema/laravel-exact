<?php

declare(strict_types=1);

namespace Fridzema\Exact\Support;

use InvalidArgumentException;

/**
 * Literals for OData v2 `$filter` strings. Exact has no parameter binding, so a value
 * that is pasted into a filter must be quoted or validated first.
 */
final class OData
{
    /** A string literal: wrapped in single quotes, with each single quote doubled. */
    public static function string(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /** A guid literal. Only the canonical 8-4-4-4-12 form passes; anything else cannot be quoted safely. */
    public static function guid(string $value): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value) !== 1) {
            throw new InvalidArgumentException('Not a valid GUID.');
        }

        return "guid'{$value}'";
    }
}
