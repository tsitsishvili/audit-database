<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseMetricsStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseServiceProvider;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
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

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
