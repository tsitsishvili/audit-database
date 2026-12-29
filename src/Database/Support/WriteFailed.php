<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * A write to an audit table that the database refused. It stands in for Laravel's QueryException, whose message holds
 * the SQL with its values filled in, here whole records, and ends up in the application log and in `failed_jobs`.
 *
 * It names the table and the database's error codes and takes nothing else from the caught exception: a driver's own
 * message can quote a value, and a previous exception would be logged along with this one.
 */
final class WriteFailed extends RuntimeException
{
    public static function for(string $table, QueryException $e): self
    {
        $details        = [class_basename($e)];
        [$state, $code] = [$e->errorInfo[0] ?? null, $e->errorInfo[1] ?? null];

        if ($state !== null) {
            $details[] = "SQLSTATE {$state}";
        }

        if ($code !== null) {
            $details[] = "driver code {$code}";
        }

        return new self("Could not write to [{$table}] (".implode(', ', $details).').');
    }
}
