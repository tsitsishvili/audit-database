<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Database\Support\WriteFailed;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs on in-memory SQLite, or on the server that AUDIT_TEST_DB names (see UsesAuditDatabase), against the activity
 * log table. The store contracts cover the rest of what both stores do through this class.
 */
final class DocumentTableTest extends TestCase
{
    use UsesAuditDatabase;

    private const TABLE = 'audit_activity_logs';

    public function test_upsert_keeps_a_statement_under_four_megabytes_of_documents(): void
    {
        // About 900 KB each, so four fit in a statement and a fifth would not.
        $payload = str_repeat('x', 900_000);
        $rows    = [];

        for ($i = 0; $i < 10; $i++) {
            $rows[] = $this->row("large-{$i}", record: ['payload' => $payload]);
        }

        $inserts = $this->inserts(fn () => $this->documents()->upsert($rows));

        $this->assertSame([4, 4, 2], array_map(static fn (array $insert): int => count($insert['bindings']) / 6, $inserts));

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame($payload, $this->documents()->find("large-{$i}")['payload'] ?? null);
        }
    }

    public function test_upsert_writes_at_most_500_rows_per_statement(): void
    {
        $rows = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = $this->row("small-{$i}");
        }

        $inserts = $this->inserts(fn () => $this->documents()->upsert($rows));

        $this->assertSame([500, 500, 1], array_map(static fn (array $insert): int => count($insert['bindings']) / 6, $inserts));
        $this->assertSame(1001, $this->audit()->table(self::TABLE)->count());
    }

    public function test_upsert_keeps_the_last_copy_of_an_event_id(): void
    {
        $this->documents()->upsert([$this->row('event', record: ['attempt' => 1])]);
        $this->documents()->upsert([
            $this->row('event', record: ['attempt' => 2]),
            $this->row('event', record: ['attempt' => 3]),
        ]);

        $this->assertSame(1, $this->audit()->table(self::TABLE)->count());
        $this->assertSame(['event_id' => 'event', 'attempt' => 3, '_id' => 'event'], $this->documents()->find('event'));
    }

    public function test_a_record_as_deep_as_json_can_hold_reads_back_as_written(): void
    {
        // The record is the first of its 1,000 levels, which is as deep as the Elasticsearch driver stores one too.
        $value  = self::nested(999);
        $record = ['event_id' => 'deepest', 'value' => $value, '_id' => 'deepest'];

        $this->documents()->upsert([$this->row('deepest', record: ['value' => $value])]);

        $page = $this->documents()->page($this->documents()->query(), 1, 25, '@timestamp', 'desc');

        // Compared with ===, because a failed assertSame() would print both.
        $this->assertTrue($record === $this->documents()->find('deepest'), 'The deepest record came back changed.');
        $this->assertTrue([$record] === $page['hits'], 'The page did not hold the deepest record as written.');
    }

    public function test_a_record_json_cannot_hold_is_stored_without_those_parts(): void
    {
        $this->documents()->upsert([
            $this->row('deep', record: ['value' => self::nested(1000), 'kept' => ['x' => 1.5]]),
            $this->row('numbers', record: ['amount' => NAN, 'rates' => [INF, -INF, 2.0]]),
        ]);

        $this->assertSame(
            ['event_id' => 'numbers', 'amount' => 'NAN', 'rates' => ['INF', '-INF', 2.0], '_id' => 'numbers'],
            $this->documents()->find('numbers'),
        );

        $deep = $this->documents()->find('deep');

        $this->assertNotNull($deep);
        $this->assertSame(['x' => 1.5], $deep['kept']);

        // The record and 63 levels of the value are kept.
        $levels = 1;
        $value  = $deep['value'];

        while (is_array($value)) {
            $levels++;
            $value = $value[0];
        }

        $this->assertSame(64, $levels);
        $this->assertSame('[removed by audit-database: nested more than 64 levels deep]', $value);
    }

    public function test_an_object_json_writes_too_deep_is_stored_as_a_note_and_its_row_can_be_read(): void
    {
        // json_encode() writes an object by the object's own rules, so nothing can be taken out of the middle of one.
        $deep = 1;

        for ($i = 0; $i < DocumentTable::MAX_DEPTH; $i++) {
            $deep = (object) ['next' => $deep];
        }

        $this->documents()->upsert([
            $this->row('object', record: ['value' => $deep, 'kept' => (object) ['empty' => (object) [], 'list' => [], 'amount' => 2.0]]),
        ]);

        $this->assertSame(
            [
                'event_id' => 'object',
                'value'    => '[removed by audit-database: nested more than 64 levels deep]',
                'kept'     => ['empty' => [], 'list' => [], 'amount' => 2.0],
                '_id'      => 'object',
            ],
            $this->documents()->find('object'),
        );

        // An object that fits is stored as json_encode() writes it.
        $this->assertStringContainsString(
            '"kept":{"empty":{},"list":[],"amount":2.0}',
            (string) $this->audit()->table(self::TABLE)->where('event_id', 'object')->value('document'),
        );
    }

    public function test_page_sorts_ids_and_reads_only_the_page_of_documents(): void
    {
        $this->documents()->upsert([
            $this->row('early', '2026-12-16 09:00:00.000', action: 'b'),
            $this->row('late', '2026-12-16 11:00:00.000', action: 'b'),
            $this->row('middle', '2026-12-16 10:00:00.000', action: 'a'),
        ]);

        $this->audit()->enableQueryLog();

        try {
            $result = $this->documents()->page($this->documents()->query(), 1, 2, 'action', 'desc');

            $queries = array_column($this->audit()->getQueryLog(), 'query');
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Ties are broken newest first.
        $this->assertSame(['late', 'early'], array_column($result['hits'], 'event_id'));
        $this->assertSame(3, $result['total']);

        // The count, the sorted page of ids, then the documents of those ids alone.
        $this->assertCount(3, $queries);
        $this->assertStringNotContainsString('document', $queries[1]);
        $this->assertStringContainsString('document', $queries[2]);
    }

    public function test_page_skips_a_row_pruned_between_its_page_of_ids_and_their_documents(): void
    {
        $this->documents()->upsert([
            $this->row('newest', '2026-12-16 12:00:00.000'),
            $this->row('pruned', '2026-12-16 11:00:00.000'),
            $this->row('oldest', '2026-12-16 10:00:00.000'),
        ]);

        // As soon as the page of ids is read, a prune running alongside deletes one of its rows.
        $deleted = false;

        $this->audit()->listen(function (QueryExecuted $query) use (&$deleted): void {
            if (! $deleted && $query->connectionName === $this->auditConnection && str_contains($query->sql, ' limit ')) {
                $deleted = true;

                $this->audit()->table(self::TABLE)->where('event_id', 'pruned')->delete();
            }
        });

        $result = $this->documents()->page($this->documents()->query(), 1, 25, '@timestamp', 'desc');

        $this->assertTrue($deleted, 'No page of ids was read.');
        $this->assertSame(3, $result['total']);
        $this->assertSame(['newest', 'oldest'], array_column($result['hits'], 'event_id'));
    }

    public function test_prune_deletes_in_batches_until_none_are_left(): void
    {
        $past   = DocumentTable::datetime(CarbonImmutable::now('UTC')->subDay());
        $future = DocumentTable::datetime(CarbonImmutable::now('UTC')->addDay());
        $rows   = [];

        for ($i = 0; $i < 1001; $i++) {
            $rows[] = $this->row("expired-{$i}", expiresAt: $past);
        }

        $this->documents()->upsert([...$rows, $this->row('forever'), $this->row('not-yet', expiresAt: $future)]);
        $this->audit()->enableQueryLog();

        try {
            $this->assertSame(1001, $this->documents()->prune());

            $deletes = array_values(array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'delete'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // Each delete names at most 1,000 ids, so no single statement holds its locks for long.
        $this->assertSame([1000, 1], array_map(static fn (array $delete): int => count($delete['bindings']), $deletes));
        $this->assertEqualsCanonicalizing(['forever', 'not-yet'], $this->audit()->table(self::TABLE)->pluck('event_id')->all());
        $this->assertSame(0, $this->documents()->prune());
    }

    public function test_distinct_lists_values_in_order_without_nulls_up_to_the_limit(): void
    {
        $this->documents()->upsert([
            $this->row('1', action: 'c'),
            $this->row('2', action: 'a'),
            $this->row('3', action: 'c'),
            $this->row('4', action: 'b'),
            $this->row('5'),
        ]);

        $this->assertSame(['a', 'b', 'c'], $this->documents()->distinct('action', 10));
        $this->assertSame(['a', 'b'], $this->documents()->distinct('action', 2));
    }

    public function test_counts_lists_the_most_frequent_filtered_values_without_nulls_up_to_the_limit(): void
    {
        $rows = [];

        foreach (['c', 'c', 'c', 'b', 'a', 'd', null, null, null, null, 'excluded', 'excluded'] as $i => $action) {
            $rows[] = $this->row("row-{$i}", action: $action);
        }

        $this->documents()->upsert($rows);

        $filtered = $this->documents()->query()->whereNotIn('event_id', ['row-10', 'row-11']);

        $this->assertSame(['c' => 3, 'a' => 1, 'b' => 1], $this->documents()->counts($filtered, 'action', 3));
    }

    public function test_distinct_matches_the_plain_distinct_query_and_skip_scans_on_postgresql(): void
    {
        $actions = ['', 'Zeta', 'alpha', 'Alpha', 'beta', 'ünïcode', '日本', 'alpha', 'beta', 'beta', '10', '9'];
        $rows    = [];

        foreach ($actions as $i => $action) {
            $rows[] = $this->row((string) $i, action: $action);
        }

        $rows[] = $this->row('null', action: null);
        $this->documents()->upsert($rows);

        foreach ([3, 100] as $limit) {
            $plain = $this->audit()->table(self::TABLE)->whereNotNull('action')->distinct()->orderBy('action')->limit($limit)->pluck('action')
                ->map(static fn (mixed $value): string => (string) $value)->all();

            $this->audit()->flushQueryLog();
            $this->audit()->enableQueryLog();
            $values = $this->documents()->distinct('action', $limit);
            $this->audit()->disableQueryLog();

            // MySQL and MariaDB's default collation folds case, so "alpha" and "Alpha" are one value there.
            $this->assertSame($plain, $values);
            $this->assertGreaterThanOrEqual(min($limit, 8), count($values));
            $this->assertSame(
                $this->audit()->getDriverName() === 'pgsql',
                str_starts_with((string) ($this->audit()->getQueryLog()[0]['query'] ?? ''), 'with recursive'),
            );
        }
    }

    public function test_distinct_lists_only_the_values_of_rows_matching_every_equality(): void
    {
        $this->documents()->upsert([
            $this->row('1', action: 'a'),
            $this->row('2', action: 'b'),
            $this->row('3', action: 'c'),
            $this->row('4', action: 'd'),
        ]);
        $this->audit()->table(self::TABLE)->whereIn('event_id', ['2', '3', '4'])->update(['actor_type' => 'user']);
        $this->audit()->table(self::TABLE)->whereIn('event_id', ['1', '2', '4'])->update(['entity_type' => 'order']);

        // On PostgreSQL this is the skip scan, whose every step has to keep to the equalities.
        $this->assertSame(['b', 'd'], $this->documents()->distinct('action', 10, ['actor_type' => 'user', 'entity_type' => 'order']));
        $this->assertSame(['b'], $this->documents()->distinct('action', 1, ['actor_type' => 'user', 'entity_type' => 'order']));
        $this->assertSame([], $this->documents()->distinct('action', 10, ['actor_type' => 'nobody']));
    }

    public function test_a_failed_upsert_reports_the_table_and_error_code_without_the_rows(): void
    {
        $documents = new DocumentTable($this->audit(), 'absent_table', []);
        $row       = $this->row('event', action: 'a-secret-column-value', record: ['token' => 'a-secret-document-value']);

        foreach (['a-secret-column-value', 'a-secret-document-value'] as $marker) {
            $this->assertFailedWriteKeepsTheRecordToItself(static fn () => $documents->upsert([$row]), 'absent_table', $marker);
        }
    }

    /**
     * The framework's detectors read messages: a worker stops on a lost connection, and a transaction handles a
     * deadlock, only when the error's message says so.
     *
     * @param  array{string, int|null, string|null}|null  $errorInfo
     */
    #[DataProvider('recognisedFailures')]
    public function test_a_failed_upsert_still_tells_the_framework_what_happened(string $message, int $code, ?array $errorInfo, string $phrase): void
    {
        $row = $this->row('event', record: ['token' => 'a-secret-document-value']);
        $this->refuseStatements(self::driverError($message, $code, $errorInfo));

        $error = $this->assertFailedWriteKeepsTheRecordToItself(
            fn () => $this->documents()->upsert([$row]),
            self::TABLE,
            'a-secret-document-value',
            $phrase,
        );

        $this->assertSame($phrase === ' Lost connection.', self::detector()->lostConnection($error));
        $this->assertSame($phrase === ' Deadlock found when trying to get lock.', self::detector()->concurrencyError($error));
    }

    /**
     * @return array<string, array{string, int, array{string, int|null, string|null}|null, string}>
     */
    public static function recognisedFailures(): array
    {
        $lost     = ' Lost connection.';
        $deadlock = ' Deadlock found when trying to get lock.';

        return [
            'MySQL connection gone'  => ['SQLSTATE[HY000]: General error: 2006 MySQL server has gone away', 0, ['HY000', 2006, 'MySQL server has gone away'], $lost],
            'PostgreSQL closed'      => ['SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly', 0, ['HY000', 7, 'server closed the connection unexpectedly'], $lost],
            'MySQL deadlock'         => ['SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001, ['40001', 1213, 'Deadlock found when trying to get lock'], $deadlock],
            'PostgreSQL deadlock'    => ['SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected', 0, ['40P01', 7, 'ERROR:  deadlock detected'], $deadlock],
            'known by its code only' => ['SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access', 40001, ['40001', 7, 'ERROR:  could not serialize access'], $deadlock],
            'any other failure'      => ['SQLSTATE[23000]: Integrity constraint violation: 1048 Column cannot be null', 23000, ['23000', 1048, 'Column cannot be null'], ''],
        ];
    }

    public function test_a_record_that_mentions_a_lost_connection_or_a_deadlock_is_not_taken_for_one(): void
    {
        $documents = new DocumentTable($this->audit(), 'absent_table', []);
        $marker    = 'Lost connection. Deadlock found when trying to get lock.';

        // The framework's exception quotes the record, so its own message would match both.
        $this->assertFailedWriteKeepsTheRecordToItself(fn () => $documents->upsert([$this->row('event', action: $marker)]), 'absent_table', $marker);
    }

    public function test_an_applications_own_detectors_are_honoured(): void
    {
        if (! interface_exists(LostConnectionDetector::class)) {
            $this->markTestSkipped('This version of the framework has no detector to replace.');
        }

        $this->app->bind(LostConnectionDetector::class, static fn (): LostConnectionDetector => new class implements LostConnectionDetector
        {
            public function causedByLostConnection(Throwable $e): bool
            {
                return str_contains($e->getMessage(), 'the proxy hung up');
            }
        });

        $this->refuseStatements(self::driverError('the proxy hung up', 0, ['HY000', 1, 'the proxy hung up']));

        $this->assertFailedWriteKeepsTheRecordToItself(
            fn () => $this->documents()->upsert([$this->row('event', action: 'a-secret-column-value')]),
            self::TABLE,
            'a-secret-column-value',
            ' Lost connection.',
        );
    }

    public function test_a_transaction_is_tried_again_after_a_deadlock_in_a_write(): void
    {
        $attempts = 0;
        $deadlock = self::driverError('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001, ['40001', 1213, 'Deadlock']);

        $this->audit()->beforeExecuting(static function (string $query, array $bindings) use (&$attempts, $deadlock): void {
            if (++$attempts === 1) {
                throw new QueryException('audit', $query, $bindings, $deadlock);
            }
        });

        $this->audit()->transaction(fn () => $this->documents()->upsert([$this->row('event')]), 2);

        $this->assertSame(2, $attempts);
        $this->assertSame(1, $this->audit()->table(self::TABLE)->count());
    }

    public function test_a_failed_upserts_error_is_made_of_scalars_only(): void
    {
        $documents = new DocumentTable($this->audit(), 'absent_table', []);
        $collects  = ini_set('zend.exception_ignore_args', '0');

        try {
            $documents->upsert([$this->row('event')]);
            $this->fail('The write did not fail.');
        } catch (WriteFailed $e) {
            $frames = array_values(array_filter($e->getTrace(), static fn (array $frame): bool => ($frame['class'] ?? null) === WriteFailed::class));

            // The caught exception holds the statement and its values, and a trace keeps the arguments of its frames.
            $this->assertNotSame([], $frames);

            foreach ($frames as $frame) {
                $this->assertNotSame([], $frame['args'] ?? []);

                foreach ($frame['args'] ?? [] as $argument) {
                    $this->assertTrue($argument === null || is_scalar($argument), get_debug_type($argument).' in the trace.');
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $collects);
        }
    }

    /**
     * Makes every later statement on the audit connection fail as the framework reports a driver's error.
     */
    private function refuseStatements(PDOException $error): void
    {
        $this->audit()->beforeExecuting(static function (string $query, array $bindings) use ($error): void {
            throw new QueryException('audit', $query, $bindings, $error);
        });
    }

    /**
     * @param  array{string, int|null, string|null}|null  $errorInfo
     */
    private static function driverError(string $message, int $code, ?array $errorInfo): PDOException
    {
        $error            = new PDOException($message, $code);
        $error->errorInfo = $errorInfo;

        return $error;
    }

    /** The framework's detection, as its queue worker and its transactions use it. */
    private static function detector(): object
    {
        return new class
        {
            use DetectsConcurrencyErrors;
            use DetectsLostConnections;

            public function lostConnection(Throwable $e): bool
            {
                return $this->causedByLostConnection($e);
            }

            public function concurrencyError(Throwable $e): bool
            {
                return $this->causedByConcurrencyError($e);
            }
        };
    }

    /** A value inside $levels arrays. */
    private static function nested(int $levels): mixed
    {
        $value = 1;

        for ($i = 0; $i < $levels; $i++) {
            $value = [$value];
        }

        return $value;
    }

    private function documents(): DocumentTable
    {
        return new DocumentTable($this->audit(), self::TABLE, ['@timestamp' => 'occurred_at', 'action' => 'action']);
    }

    /**
     * A row with the six columns every test writes.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function row(
        string $eventId,
        string $occurredAt = '2026-12-16 10:00:00.000',
        ?string $action = null,
        ?string $expiresAt = null,
        array $record = [],
    ): array {
        return [
            'event_id'       => $eventId,
            'occurred_at'    => $occurredAt,
            'action'         => $action,
            'retention_days' => $expiresAt === null ? null : 1,
            'expires_at'     => $expiresAt,
            'document'       => DocumentTable::document(['event_id' => $eventId] + $record),
        ];
    }

    /**
     * The insert statements $write sends.
     *
     * @return list<array{query: string, bindings: array<int, mixed>, time: float|null}>
     */
    private function inserts(callable $write): array
    {
        $this->audit()->enableQueryLog();

        try {
            $write();

            return array_values(array_filter(
                $this->audit()->getQueryLog(),
                static fn (array $entry): bool => str_starts_with(strtolower(ltrim($entry['query'])), 'insert'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
