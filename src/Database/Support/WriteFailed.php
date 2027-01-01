<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use RuntimeException;

/**
 * A write to an audit table that the database refused. It stands in for Laravel's QueryException, whose message holds
 * the SQL with its values filled in, here whole records, and ends up in the application log and in `failed_jobs`.
 *
 * It names the table and the database's error codes and takes nothing else from the caught exception: a driver's own
 * message can quote a value, and a previous exception would be logged along with this one.
 *
 * This covers the exception's message and its string form. It does not cover an error reporter that collects the
 * arguments of a trace's frames: with `zend.exception_ignore_args=0`, the frame of DocumentTable::upsert() still holds
 * the rows.
 */
final class WriteFailed extends RuntimeException
{
    /**
     * What the framework's detectors look for in a message, in every version this package allows: a queue worker stops
     * on a lost connection, and a transaction handles a deadlock, only when the message says so.
     */
    private const LOST_CONNECTION = 'Lost connection.';

    private const CONCURRENCY_ERROR = 'Deadlock found when trying to get lock.';

    /**
     * Takes scalars only, never the caught exception, because the trace keeps this call's arguments too.
     *
     * @param  string  $exception  the class of the caught exception
     */
    public static function for(
        string $table,
        string $exception,
        int|string|null $sqlState,
        int|string|null $driverCode,
        bool $lostConnection,
        bool $concurrencyError,
    ): self {
        $details = [class_basename($exception)];

        if ($sqlState !== null) {
            $details[] = "SQLSTATE {$sqlState}";
        }

        if ($driverCode !== null) {
            $details[] = "driver code {$driverCode}";
        }

        $message = "Could not write to [{$table}] (".implode(', ', $details).'). Run php artisan elastic-audit:health.';

        if ($lostConnection) {
            $message .= ' '.self::LOST_CONNECTION;
        }

        if ($concurrencyError) {
            $message .= ' '.self::CONCURRENCY_ERROR;
        }

        return new self($message);
    }
}
