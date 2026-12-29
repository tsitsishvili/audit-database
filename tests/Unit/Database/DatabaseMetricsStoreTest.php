<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseMetricsStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseServiceProvider;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\Contracts\MetricsStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs the metrics store contract on the database driver: in-memory SQLite by default, or the server that
 * AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class DatabaseMetricsStoreTest extends MetricsStoreContractTest
{
    use UsesAuditDatabase;

    public function test_the_database_driver_resolves_the_database_store(): void
    {
        $this->assertInstanceOf(DatabaseMetricsStore::class, $this->app->make(MetricsStore::class));
    }

    public function test_an_unset_driver_resolves_the_database_store_when_the_logs_use_it(): void
    {
        config()->set('elastic_audit_metrics.driver', null);
        config()->set('activity_logs.driver', 'database');

        $this->assertInstanceOf(DatabaseMetricsStore::class, $this->app->make(MetricsStore::class));
    }

    public function test_the_store_uses_the_configured_table(): void
    {
        config()->set('audit_database.tables.metrics', 'custom_metrics');
        $this->migrateAuditDatabase(fresh: true);

        $data = LogDataFactory::metric();

        $this->store()->writeMany([$data]);

        $this->assertSame(1, $this->audit()->table('custom_metrics')->where('event_id', $data->eventId)->count());
        $this->assertSame([$data->eventId], array_column($this->store()->trace($data->traceId)['hits'], 'event_id'));
    }

    public function test_column_widths_match_the_migration(): void
    {
        $columns = [];

        foreach (Schema::connection($this->auditConnection)->getColumns('audit_metrics') as $column) {
            $columns[$column['name']] = $column;
        }

        // Every string column but the event id has a width in the map.
        $strings = array_keys(array_filter($columns, static fn (array $column): bool => $column['type_name'] === 'varchar'));

        $this->assertEqualsCanonicalizing(
            array_keys(DatabaseMetricsStore::COLUMN_WIDTHS),
            array_values(array_diff($strings, ['event_id'])),
        );

        // SQLite keeps no varchar length; MySQL, MariaDB and PostgreSQL report it in the type, e.g. varchar(255).
        foreach (DatabaseMetricsStore::COLUMN_WIDTHS as $name => $width) {
            if (preg_match('/\((\d+)\)/', (string) $columns[$name]['type'], $length) === 1) {
                $this->assertSame($width, (int) $length[1], "Width of {$name}");
            }
        }
    }

    public function test_an_over_long_name_is_cut_in_its_column_and_read_back_whole(): void
    {
        $name = str_repeat('ü', 300);
        $data = LogDataFactory::metric(['name' => $name]);

        $this->store()->writeMany([$data]);

        $this->assertSame(mb_substr($name, 0, 255), $this->audit()->table('audit_metrics')->value('name'));
        $this->assertSame($name, $this->store()->trace($data->traceId)['hits'][0]['name']);
        // The whole name, though longer than the column, still finds its row.
        $this->assertSame([$data->eventId], array_column($this->store()->transactions(['name' => $name], 1, 10)['hits'], 'event_id'));
    }

    public function test_writing_the_same_event_twice_leaves_one_row(): void
    {
        $data = LogDataFactory::metric();

        $this->store()->writeMany([$data]);
        $this->store()->writeMany([$data]);

        $this->assertSame(1, $this->audit()->table('audit_metrics')->count());
    }

    public function test_an_empty_trace_id_finds_no_trace(): void
    {
        $this->store()->writeMany([LogDataFactory::metric()]);

        $this->assertSame(['hits' => [], 'total' => 0], $this->store()->trace(''));
    }

    public function test_transactions_sort_by_their_span_count(): void
    {
        $few  = LogDataFactory::metric(['spanCount' => 2]);
        $many = LogDataFactory::metric(['spanCount' => 9]);

        $this->store()->writeMany([$many, $few]);

        $this->assertSame(
            [$few->eventId, $many->eventId],
            array_column($this->store()->transactions([], 1, 10, 'transaction.span_count', 'asc')['hits'], 'event_id'),
        );
    }

    public function test_filter_options_leave_out_what_only_spans_have(): void
    {
        $this->store()->writeMany([
            LogDataFactory::metric(),
            LogDataFactory::metric([
                'kind'   => MetricData::KIND_SPAN,
                'type'   => MetricData::TYPE_DB_QUERY,
                'source' => LogDataFactory::source(serviceName: 'billing-api'),
            ]),
        ]);

        $this->assertSame(
            ['types' => [MetricData::TYPE_HTTP_SERVER], 'services' => ['orders-api']],
            $this->store()->filterOptions(),
        );
    }

    #[DataProvider('likeCharacters')]
    public function test_a_name_filter_finds_a_name_that_contains_its_like_characters(string $fragment): void
    {
        $named = LogDataFactory::metric(['name' => "report {$fragment} done"]);

        $this->store()->writeMany([$named, LogDataFactory::metric(['name' => 'report 50x done'])]);

        $this->assertSame([$named->eventId], array_column($this->store()->transactions(['name' => $fragment], 1, 10)['hits'], 'event_id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function likeCharacters(): array
    {
        return ['percent' => ['50%'], 'underscore' => ['50_'], 'escape character' => ['50!'], 'all of them' => ['!%_!']];
    }

    #[Group('overview')]
    public function test_overview_percentiles_take_the_nearest_rank(): void
    {
        $rows = [];

        // Written slowest first, so the order of the rows cannot stand in for the order of the durations.
        for ($ms = 100; $ms >= 10; $ms -= 10) {
            $rows[] = LogDataFactory::metric(['durationMs' => (float) $ms]);
        }

        // A span's duration is no part of the transactions' figures.
        $rows[] = LogDataFactory::metric(['kind' => MetricData::KIND_SPAN, 'type' => MetricData::TYPE_DB_QUERY, 'durationMs' => 9000.0]);

        $this->store()->writeMany($rows);
        $this->audit()->enableQueryLog();

        try {
            $overview = $this->store()->overview(['timezone' => 'UTC', 'interval' => '1h']);
            $queries  = array_column($this->audit()->getQueryLog(), 'query');
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        $this->assertSame(10, $overview->total);
        $this->assertSame(55.0, $overview->averageMs);
        $this->assertSame(50.0, $overview->p50Ms);
        $this->assertSame(100.0, $overview->p95Ms);
        $this->assertSame(100.0, $overview->p99Ms);

        // The slots, three percentiles, the types and the slowest names: none reads the records.
        $this->assertCount(6, $queries);

        foreach ($queries as $query) {
            $this->assertStringNotContainsString('document', $query);
        }

        foreach ($overview->buckets as $bucket) {
            $this->assertNull($bucket->p95Ms);
        }
    }

    #[Group('overview')]
    public function test_overview_ranks_types_and_slowest_names_with_ties_in_order(): void
    {
        $rows = [];

        for ($i = 21; $i >= 1; $i--) {
            $rows[] = LogDataFactory::metric(['type' => sprintf('type-%02d', $i), 'name' => sprintf('name-%02d', $i), 'durationMs' => 50.0]);
        }

        // The largest average, though not the largest duration or the first name.
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'slow', 'durationMs' => 80.0]);
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'uneven', 'durationMs' => 90.0]);
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'uneven', 'durationMs' => 30.0]);

        $this->store()->writeMany($rows);

        $overview = $this->store()->overview([]);

        $this->assertCount(20, $overview->byType);
        $this->assertSame(['key' => 'type-21', 'count' => 4], $overview->byType[0]);
        $this->assertSame(['key' => 'type-01', 'count' => 1], $overview->byType[1]);
        $this->assertSame(
            ['slow', 'uneven', 'name-01', 'name-02', 'name-03', 'name-04', 'name-05', 'name-06', 'name-07', 'name-08'],
            array_column($overview->slowest, 'key'),
        );
        $this->assertSame([80.0, 60.0, 50.0], array_slice(array_column($overview->slowest, 'avg_ms'), 0, 3));
    }

    #[Group('overview')]
    public function test_days_start_at_local_midnight_in_overviews_and_trends(): void
    {
        // Midnight in Tbilisi is 20:00 UTC the day before.
        foreach (['2026-12-15T19:59:59.900Z', '2026-12-15T20:00:00.000Z', '2026-12-16T19:59:59.999Z'] as $timestamp) {
            $this->store()->writeMany([
                LogDataFactory::metric(['timestamp' => $timestamp]),
                $this->measured('import', 10.0, ['timestamp' => $timestamp]),
            ]);
        }

        $filters  = ['from' => '2026-12-15', 'to' => '2026-12-17', 'timezone' => 'Asia/Tbilisi', 'interval' => '1d'];
        $expected = [
            '2026-12-15T00:00:00.000+04:00' => 1,
            '2026-12-16T00:00:00.000+04:00' => 2,
            '2026-12-17T00:00:00.000+04:00' => 0,
        ];

        $this->assertSame($expected, array_column(array_map(
            static fn (MetricsOverviewBucket $bucket): array => (array) $bucket,
            $this->store()->overview($filters)->buckets,
        ), 'count', 'start'));

        $this->assertSame($expected, array_column($this->store()->functionStatistics($filters)[0]['trend'], 'count', 'at'));
    }

    public function test_a_window_with_too_many_buckets_is_refused_before_reading_rows(): void
    {
        $this->store()->writeMany([LogDataFactory::metric(), $this->measured('import', 10.0)]);

        $window = ['from' => '0001-01-01', 'to' => '9999-12-31', 'timezone' => 'UTC', 'interval' => '1h'];
        $reads  = [
            'hourly' => fn () => $this->store()->overview($window),
            // A trend this long falls back to days, which are still too many.
            'daily' => fn () => $this->store()->functionStatistics($window),
        ];

        $this->audit()->enableQueryLog();

        try {
            foreach ($reads as $unit => $read) {
                $message = null;

                try {
                    $read();
                } catch (RuntimeException $e) {
                    $message = $e->getMessage();
                }

                $this->assertSame("The overview window spans more than 65536 {$unit} buckets; narrow the date range.", $message);
            }

            $this->assertSame([], $this->audit()->getQueryLog());
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }
    }

    public function test_function_percentiles_take_the_nearest_rank(): void
    {
        $this->store()->writeMany([
            ...array_map(fn (float $ms): MetricData => $this->measured('import', $ms), [40.0, 10.0, 30.0, 20.0]),
            $this->measured('export', 7.0),
        ]);

        $rows = array_column($this->store()->functionStatistics([]), null, 'key');

        $this->assertSame(30.0, $rows['import']['p75_ms']);
        $this->assertSame(40.0, $rows['import']['p95_ms']);
        $this->assertSame(7.0, $rows['export']['p75_ms']);
        $this->assertSame(7.0, $rows['export']['p95_ms']);
    }

    public function test_a_trend_lists_every_bucket_of_the_window_without_percentiles(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 10.0, ['timestamp' => '2026-12-16T12:50:00.000Z']),
            $this->measured('import', 10.0, ['timestamp' => '2026-12-16T10:20:00.000Z']),
            $this->measured('import', 10.0, ['timestamp' => '2026-12-16T10:05:00.000Z']),
            $this->measured('export', 10.0, ['timestamp' => '2026-12-16T11:05:00.000Z']),
        ]);

        $rows = array_column($this->store()->functionStatistics([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T13:30',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]), null, 'key');

        $this->assertSame([
            ['at' => '2026-12-16T09:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
            ['at' => '2026-12-16T10:00:00.000+00:00', 'p75_ms' => null, 'count' => 2],
            ['at' => '2026-12-16T11:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
            ['at' => '2026-12-16T12:00:00.000+00:00', 'p75_ms' => null, 'count' => 1],
            ['at' => '2026-12-16T13:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
        ], $rows['import']['trend']);
        $this->assertSame([0, 0, 1, 0, 0], array_column($rows['export']['trend'], 'count'));
    }

    public function test_an_open_window_trends_by_day_over_the_days_the_functions_ran(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 10.0, ['timestamp' => '2026-12-14T10:00:00.000Z']),
            $this->measured('export', 10.0, ['timestamp' => '2026-12-16T10:00:00.000Z']),
        ]);

        $rows = array_column($this->store()->functionStatistics(['interval' => '1h']), null, 'key');

        $this->assertSame([
            '2026-12-14T00:00:00.000+00:00' => 1,
            '2026-12-15T00:00:00.000+00:00' => 0,
            '2026-12-16T00:00:00.000+00:00' => 0,
        ], array_column($rows['import']['trend'], 'count', 'at'));
        $this->assertSame([0, 0, 1], array_column($rows['export']['trend'], 'count'));
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('functionSorts')]
    public function test_functions_are_ranked_before_they_are_cut_to_size(string $sort, array $expected): void
    {
        $this->store()->writeMany([
            // The largest p95, average and maximum, and the smallest total, calls and own time.
            $this->measured('spike', 90.0, ['code' => ['self_ms' => 1.0]]),
            ...array_map(fn (): MetricData => $this->measured('steady', 50.0, ['code' => ['self_ms' => 2.0]]), range(1, 4)),
            ...array_map(fn (): MetricData => $this->measured('frequent', 20.0, ['code' => ['self_ms' => 3.0]]), range(1, 8)),
        ]);

        $this->assertSame($expected, array_column($this->store()->functionStatistics([], size: 2, sort: $sort), 'key'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function functionSorts(): array
    {
        return [
            'p95'     => [MetricsStore::SORT_P95, ['spike', 'steady']],
            'average' => [MetricsStore::SORT_AVERAGE, ['spike', 'steady']],
            'total'   => [MetricsStore::SORT_TOTAL, ['steady', 'frequent']],
            'calls'   => [MetricsStore::SORT_CALLS, ['frequent', 'steady']],
            'self'    => [MetricsStore::SORT_SELF, ['frequent', 'steady']],
            'unknown' => ['nonsense', ['frequent', 'steady']],
        ];
    }

    public function test_equal_functions_are_listed_in_name_order_and_no_own_time_counts_as_zero(): void
    {
        $this->store()->writeMany([
            $this->measured('c', 10.0),
            $this->measured('b', 10.0, ['code' => ['self_ms' => 0.0]]),
            $this->measured('a', 10.0),
        ]);

        foreach ([MetricsStore::SORT_SELF, MetricsStore::SORT_P95] as $sort) {
            $rows = $this->store()->functionStatistics([], size: 2, sort: $sort);

            $this->assertSame(['a', 'b'], array_column($rows, 'key'));
            $this->assertSame([0.0, 0.0], array_column($rows, 'self_ms'));
        }

        $this->assertSame(['a', 'b'], array_column($this->store()->functions([], 2), 'key'));
    }

    public function test_function_statistics_take_three_queries_however_many_functions_there_are(): void
    {
        $this->store()->writeMany(array_map(fn (int $i): MetricData => $this->measured("function-{$i}", 10.0), range(1, 30)));

        foreach ([MetricsStore::SORT_SELF, MetricsStore::SORT_P95] as $sort) {
            $this->audit()->enableQueryLog();

            try {
                // An open window is aggregated once: it has no window before it.
                $this->assertCount(30, $this->store()->functionStatistics([], sort: $sort));
                $this->assertCount(3, $this->audit()->getQueryLog());
            } finally {
                $this->audit()->disableQueryLog();
                $this->audit()->flushQueryLog();
            }
        }
    }

    public function test_functions_leave_out_other_spans_and_honour_the_filters(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 10.0),
            $this->measured('import', 30.0, ['type' => MetricData::TYPE_APP_FUNCTION_PROFILED]),
            $this->measured('export', 20.0, ['source' => LogDataFactory::source(serviceName: 'billing-api')]),
            $this->measured('import', 500.0, ['type' => MetricData::TYPE_DB_QUERY]),
            LogDataFactory::metric(['name' => 'import', 'durationMs' => 700.0]),
        ]);

        $figures = static fn (array $rows): array => array_map(
            static fn (array $row): array => [$row['key'], $row['count'], $row['total_ms'], $row['exact']],
            $rows,
        );

        foreach ([$this->store()->functions(...), $this->store()->functionStatistics(...)] as $read) {
            $sorted = static fn (array $rows): array => collect($figures($rows))->sortBy(0)->values()->all();

            $this->assertSame([['export', 1, 20.0, true], ['import', 2, 40.0, false]], $sorted($read([])));
            $this->assertSame([['export', 1, 20.0, true]], $figures($read(['service' => 'billing-api'])));
            $this->assertSame([['import', 1, 10.0, true]], $figures($read(['type' => MetricData::TYPE_APP_FUNCTION, 'name' => 'import'])));
        }
    }

    protected static function driverProviders(): array
    {
        return [DatabaseServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.driver', 'database');
    }

    protected function store(): MetricsStore
    {
        $store = $this->app->make(MetricsStore::class);

        $this->assertInstanceOf(DatabaseMetricsStore::class, $store);

        return $store;
    }

    /**
     * A call of measured application code.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function measured(string $name, float $durationMs, array $overrides = []): MetricData
    {
        return LogDataFactory::metric([
            'kind'       => MetricData::KIND_SPAN,
            'type'       => MetricData::TYPE_APP_FUNCTION,
            'name'       => $name,
            'durationMs' => $durationMs,
            ...$overrides,
        ]);
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
