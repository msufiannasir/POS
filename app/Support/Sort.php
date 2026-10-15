<?php

namespace App\Support;

/**
 * Safe sorting helpers for list/report endpoints.
 *
 * The SPA (vue-good-table remote mode) sends `SortField` / `SortType` from the
 * client. Feeding those straight into Eloquent `orderBy()` let a caller pass an
 * arbitrary identifier (unauthorized column sort, error-based info-disclosure,
 * joined-table column references) and an invalid direction throws a 500.
 *
 * These helpers constrain the column to a plain SQL identifier and normalize the
 * direction to asc/desc.
 */
class Sort
{
    /** Constrain a client sort column to a plain identifier, else fall back. */
    public static function field($field, string $default = 'id'): string
    {
        return (is_string($field) && $field !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $field))
            ? $field
            : $default;
    }

    /** Normalize a client sort direction to 'asc' or 'desc' (default desc). */
    public static function dir($dir): string
    {
        return strtolower((string) $dir) === 'asc' ? 'asc' : 'desc';
    }
}
