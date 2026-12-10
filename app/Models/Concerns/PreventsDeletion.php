<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Financial records (subscriptions, payments) are permanent history. Any
 * attempt to delete one through Eloquent is a programming error, so it is
 * stopped before the query runs. The database foreign keys (RESTRICT) are
 * the second line of defence for rows that something else still points at.
 */
trait PreventsDeletion
{
    public static function bootPreventsDeletion(): void
    {
        static::deleting(function ($model): never {
            throw new LogicException(class_basename($model).' records are financial history and cannot be deleted.');
        });
    }
}
