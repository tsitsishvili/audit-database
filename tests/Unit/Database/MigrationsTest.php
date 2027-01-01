<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

class MigrationsTest extends TestCase
{
    use UsesAuditDatabase;

    private const SOURCE_COLUMNS = ['source_app', 'source_runtime', 'source_name'];

    private const SOURCE_INDEXES = ['source_app,occurred_at', 'source_name,occurred_at', 'source_runtime,occurred_at'];

    public function test_migrations_create_both_tables_with_the_expected_columns(): void
    {
        $schema = Schema::connection('audit');

        $this->assertTrue($schema->hasColumns('audit_http_logs', [
            'id', 'event_id', 'occurred_at', 'provider', 'event_type', 'direction', 'request_id', 'trace_id',
            'service_name', 'execution_type', 'execution_name', 'source_app', 'source_runtime', 'source_name',
            'http_method', 'http_path', 'http_status_code', 'http_status_class', 'http_latency_ms', 'http_timed_out',
            'entity_type', 'entity_id', 'external_id', 'success', 'retention_days', 'expires_at', 'document',
        ]));
        $this->assertTrue($schema->hasColumns('audit_activity_logs', [
            'id', 'event_id', 'occurred_at', 'action', 'actor_type', 'actor_id', 'entity_type', 'entity_id',
            'request_id', 'trace_id', 'service_name', 'execution_type', 'execution_name',
            'source_app', 'source_runtime', 'source_name', 'success', 'retention_days', 'expires_at', 'document',
        ]));
    }

    public function test_migrations_create_the_indexes_the_queries_use(): void
    {
        $this->assertSame([
            'event_id (unique)',
            'direction,occurred_at',
            'entity_id,occurred_at',
            'event_type,occurred_at',
            'execution_name,occurred_at',
            'execution_type,occurred_at',
            'expires_at',
            'external_id',
            'http_status_class,occurred_at',
            'http_timed_out,occurred_at',
            'occurred_at',
            'provider,occurred_at',
            'request_id',
            'service_name,occurred_at',
            'source_app,occurred_at',
            'source_name,occurred_at',
            'source_runtime,occurred_at',
            'success,occurred_at',
            'trace_id',
        ], $this->indexes('audit_http_logs'));

        $this->assertSame([
            'event_id (unique)',
            'action,occurred_at',
            'actor_id,occurred_at',
            'actor_type,occurred_at',
            'entity_id,occurred_at',
            'entity_type,occurred_at',
            'execution_name,occurred_at',
            'execution_type,occurred_at',
            'expires_at',
            'occurred_at',
            'request_id',
            'service_name,occurred_at',
            'source_app,occurred_at',
            'source_name,occurred_at',
            'source_runtime,occurred_at',
            'success,occurred_at',
            'trace_id',
        ], $this->indexes('audit_activity_logs'));

        $this->assertSame([
            'event_id (unique)',
            'expires_at',
            'kind,occurred_at,id,duration_ms,outcome,profile_id,type,name',
            'kind,service_name',
            'kind,type,occurred_at,id,name,duration_ms,self_ms',
            'trace_id,occurred_at',
        ], $this->indexes('audit_metrics'));
    }

    public function test_the_source_columns_are_added_to_tables_that_hold_rows_and_removed_again(): void
    {
        $connection = $this->app['db']->connection('audit');
        $schema     = $connection->getSchemaBuilder();
        $tables     = ['audit_http_logs', 'audit_activity_logs'];

        $this->migrateWithoutSourceColumns();

        $before = [];

        foreach ($tables as $table) {
            $before[$table] = [$schema->getColumnListing($table), $this->indexes($table)];
            $this->insertRow($table, 'before');
        }

        $this->migrateAuditDatabase();

        foreach ($tables as $table) {
            $this->assertTrue($schema->hasColumns($table, self::SOURCE_COLUMNS));
            // Code that does not know the columns yet keeps writing.
            $this->insertRow($table, 'between');
            $this->assertSame(2, $connection->table($table)->whereNull(self::SOURCE_COLUMNS)->count());
        }

        $this->rollBackSourceColumns();

        foreach ($tables as $table) {
            $this->assertSame($before[$table], [$schema->getColumnListing($table), $this->indexes($table)]);
            $this->insertRow($table, 'after');
            $this->assertSame(['before', 'between', 'after'], $connection->table($table)->orderBy('id')->pluck('event_id')->all());
        }
    }

    #[DataProvider('auditTables')]
    public function test_a_missing_table_of_a_log_on_another_driver_is_skipped(string $missing, string $kept, string $log): void
    {
        config()->set(['http_logs.driver' => 'database', 'activity_logs.driver' => 'database', "{$log}.driver" => 'elasticsearch']);
        $this->migrateWithoutSourceColumns();
        $schema = Schema::connection('audit');
        $schema->drop($missing);

        $this->migrateAuditDatabase();

        $this->assertFalse($schema->hasTable($missing));
        $this->assertTrue($schema->hasColumns($kept, self::SOURCE_COLUMNS));
        $this->assertSame(self::SOURCE_INDEXES, $this->sourceIndexes($kept));
    }

    #[DataProvider('auditTables')]
    public function test_a_missing_table_of_a_log_on_the_database_driver_fails_the_migration(string $missing, string $kept, string $log): void
    {
        // Only the log whose table is missing uses this driver; the other table is still upgraded.
        config()->set(['http_logs.driver' => 'elasticsearch', 'activity_logs.driver' => 'elasticsearch', "{$log}.driver" => 'database']);
        $this->migrateWithoutSourceColumns();
        $schema = Schema::connection('audit');
        $schema->drop($missing);

        // Run by itself, because `migrate` undoes both tables when it fails on a server that can roll schema changes back.
        $this->app['db']->setDefaultConnection('audit');
        $error = null;

        try {
            $this->sourceColumnsMigration()->up();
        } catch (RuntimeException $error) {
        }

        $this->assertNotNull($error, 'The migration skipped a table its log uses.');
        $this->assertStringContainsString("[{$missing}]", $error->getMessage());
        $this->assertStringContainsString('[audit] connection', $error->getMessage());
        $this->assertStringContainsString('AUDIT_DB_CONNECTION', $error->getMessage());
        $this->assertStringContainsString("tables.{$log} in config/audit_database.php", $error->getMessage());
        $this->assertStringContainsString('Nothing was changed for that table', $error->getMessage());
        $this->assertStringNotContainsString("[{$kept}]", $error->getMessage());
        $this->assertFalse($schema->hasTable($missing));
        $this->assertTrue($schema->hasColumns($kept, self::SOURCE_COLUMNS));
        $this->assertSame(self::SOURCE_INDEXES, $this->sourceIndexes($kept));
    }

    public function test_a_failed_run_is_not_recorded_and_the_next_one_works_once_the_table_name_is_right(): void
    {
        config()->set(['http_logs.driver' => 'database', 'activity_logs.driver' => 'database']);
        $this->migrateWithoutSourceColumns();
        config()->set('audit_database.tables.http_logs', 'mistyped');

        try {
            $this->migrateAuditDatabase();
            $this->fail('The migration skipped a table its log uses.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('[mistyped]', $error->getMessage());
        }

        config()->set('audit_database.tables.http_logs', 'audit_http_logs');
        $this->migrateAuditDatabase();

        foreach (['audit_http_logs', 'audit_activity_logs'] as $table) {
            $this->assertTrue(Schema::connection('audit')->hasColumns($table, self::SOURCE_COLUMNS));
            $this->assertSame(self::SOURCE_INDEXES, $this->sourceIndexes($table));
        }
    }

    #[DataProvider('auditTables')]
    public function test_the_source_columns_are_removed_from_one_table_when_the_other_is_missing(string $missing, string $kept, string $log): void
    {
        // A rollback has nothing to undo on a missing table, whichever driver its log uses.
        config()->set("{$log}.driver", 'database');
        $schema = Schema::connection('audit');
        $schema->drop($missing);

        $this->rollBackSourceColumns();

        $this->assertFalse($schema->hasTable($missing));
        $this->assertSame([], array_values(array_intersect(self::SOURCE_COLUMNS, $schema->getColumnListing($kept))));
        $this->assertSame([], $this->sourceIndexes($kept));
    }

    public function test_adding_the_source_columns_again_changes_nothing(): void
    {
        $schema = Schema::connection('audit');
        $state  = fn (): array => array_map(
            fn (string $table): array => [$schema->getColumns($table), $this->indexes($table)],
            ['audit_http_logs', 'audit_activity_logs'],
        );
        $before = $state();

        $this->forgetSourceColumnsMigration();
        $this->migrateAuditDatabase();

        $this->assertSame($before, $state());
    }

    public function test_a_run_that_stopped_part_way_is_completed_by_the_next_and_can_be_rolled_back(): void
    {
        // MySQL keeps what a failed migration already changed: here one table lacks two indexes, the other everything.
        $schema = Schema::connection('audit');
        $this->migrateWithoutSourceColumns();
        $schema->table('audit_http_logs', function (Blueprint $table): void {
            $table->string('source_app', 64)->nullable();
            $table->string('source_runtime', 16)->nullable();
            $table->string('source_name', 80)->nullable();
            $table->index(['source_app', 'occurred_at']);
        });

        $this->migrateAuditDatabase();

        foreach (['audit_http_logs', 'audit_activity_logs'] as $table) {
            $this->assertTrue($schema->hasColumns($table, self::SOURCE_COLUMNS));
            $this->assertSame(self::SOURCE_INDEXES, $this->sourceIndexes($table));
        }

        // The same for a rollback that stopped after one table.
        $schema->table('audit_http_logs', function (Blueprint $table): void {
            $table->dropIndex(['source_app', 'occurred_at']);
            $table->dropIndex(['source_runtime', 'occurred_at']);
            $table->dropIndex(['source_name', 'occurred_at']);
            $table->dropColumn(self::SOURCE_COLUMNS);
        });

        $this->rollBackSourceColumns();

        foreach (['audit_http_logs', 'audit_activity_logs'] as $table) {
            $this->assertSame([], array_values(array_intersect(self::SOURCE_COLUMNS, $schema->getColumnListing($table))));
        }
    }

    public function test_pretending_to_add_the_source_columns_shows_the_statements(): void
    {
        $this->migrateWithoutSourceColumns();

        $this->artisan('migrate', [
            '--database' => 'audit',
            '--path'     => $this->auditMigrationsPath(),
            '--realpath' => true,
            '--pretend'  => true,
        ])->expectsOutputToContain('audit_http_logs_source_app_occurred_at_index')->assertSuccessful();

        $this->assertFalse(Schema::connection('audit')->hasColumn('audit_http_logs', 'source_app'));
    }

    public function test_pretending_on_an_empty_database_does_not_fail(): void
    {
        config()->set(['http_logs.driver' => 'database', 'activity_logs.driver' => 'database']);
        $this->dropAuditTables();

        $this->artisan('migrate', [
            '--database' => 'audit',
            '--path'     => $this->auditMigrationsPath(),
            '--realpath' => true,
            '--pretend'  => true,
        ])->assertSuccessful();

        $this->assertFalse(Schema::connection('audit')->hasTable('audit_http_logs'));
    }

    /**
     * @return iterable<string, array{string, string, string}> the missing table, the other one, and the log of the missing one
     */
    public static function auditTables(): iterable
    {
        yield 'no HTTP logs table' => ['audit_http_logs', 'audit_activity_logs', 'http_logs'];

        yield 'no activity logs table' => ['audit_activity_logs', 'audit_http_logs', 'activity_logs'];
    }

    public function test_table_names_come_from_config(): void
    {
        config()->set('audit_database.tables.http_logs', 'custom_http');
        config()->set('audit_database.tables.activity_logs', 'custom_activity');

        $this->migrateAuditDatabase(fresh: true);

        $schema = Schema::connection('audit');
        $this->assertTrue($schema->hasTable('custom_http'));
        $this->assertTrue($schema->hasTable('custom_activity'));
        $this->assertFalse($schema->hasTable('audit_http_logs'));
        $this->assertTrue($schema->hasColumn('custom_http', 'source_name'));
        $this->assertTrue($schema->hasColumn('custom_activity', 'source_name'));
    }

    public function test_migrations_run_on_the_configured_connection(): void
    {
        $this->assertTrue(Schema::connection('audit')->hasTable('audit_http_logs'));
        $this->assertFalse(Schema::connection('testing')->hasTable('audit_http_logs'));
        $this->assertFalse(Schema::connection('testing')->hasTable('audit_activity_logs'));
    }

    public function test_the_provider_merges_its_config(): void
    {
        $this->assertSame('audit_http_logs', config('audit_database.tables.http_logs'));
        $this->assertSame('audit_activity_logs', config('audit_database.tables.activity_logs'));
    }

    #[DataProvider('metricNameColumns')]
    public function test_metric_names_get_a_binary_collation_only_where_the_usual_one_merges_them(string $driver, string $column): void
    {
        // Pretending collects the statements without connecting, so no server is needed.
        config()->set('database.connections.rendered', ['driver' => $driver, 'database' => 'audit', 'prefix' => '']);
        config()->set('audit_database.connection', 'rendered');
        $this->app['db']->setDefaultConnection('rendered');

        $migration  = require $this->auditMigrationsPath().'/2026_12_28_000000_create_audit_metrics_table.php';
        $statements = array_column($this->app['db']->connection('rendered')->pretend(static fn () => $migration->up()), 'query');

        $this->assertStringContainsString(", {$column}, ", $statements[0]);
        // No other column gets one.
        $this->assertSame(substr_count($column, 'collate'), substr_count($statements[0], 'collate'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function metricNameColumns(): iterable
    {
        yield 'mysql' => ['mysql', "`name` varchar(255) character set utf8mb4 collate 'utf8mb4_bin' not null"];

        yield 'mariadb' => ['mariadb', "`name` varchar(255) character set utf8mb4 collate 'utf8mb4_bin' not null"];

        yield 'pgsql' => ['pgsql', '"name" varchar(255) not null'];

        yield 'sqlite' => ['sqlite', '"name" varchar not null'];
    }

    private function sourceColumnsMigration(): Migration
    {
        return require $this->auditMigrationsPath().'/2026_12_24_000000_add_source_columns_to_audit_log_tables.php';
    }

    /** Rolls back the migration that adds the source columns, and with it those that came after it. */
    private function rollBackSourceColumns(): void
    {
        $steps = count(array_filter(
            glob($this->auditMigrationsPath().'/*.php') ?: [],
            static fn (string $file): bool => basename($file) >= '2026_12_24',
        ));

        $this->artisan('migrate:rollback', [
            '--database' => 'audit',
            '--path'     => $this->auditMigrationsPath(),
            '--realpath' => true,
            '--step'     => $steps,
        ])->assertSuccessful();
    }

    /** Leaves the tables as they are, so the next migrate runs the migration on them again. */
    private function forgetSourceColumnsMigration(): void
    {
        $deleted = $this->app['db']->connection('audit')->table('migrations')
            ->where('migration', '2026_12_24_000000_add_source_columns_to_audit_log_tables')
            ->delete();

        $this->assertSame(1, $deleted);
    }

    /** @return list<string> */
    private function sourceIndexes(string $table): array
    {
        return array_values(array_filter($this->indexes($table), static fn (string $index): bool => str_starts_with($index, 'source_')));
    }

    private function insertRow(string $table, string $eventId): void
    {
        $this->app['db']->connection('audit')->table($table)->insert([
            'event_id'    => $eventId,
            'occurred_at' => '2026-12-16 10:00:00.000',
            'document'    => '{}',
        ]);
    }

    /**
     * The table's indexes other than the primary key, as their columns in order, unique ones first.
     *
     * @return list<string>
     */
    private function indexes(string $table): array
    {
        $indexes = [];

        foreach (Schema::connection('audit')->getIndexes($table) as $index) {
            if (! $index['primary']) {
                $indexes[] = implode(',', $index['columns']).($index['unique'] ? ' (unique)' : '');
            }
        }

        usort($indexes, static fn (string $a, string $b): int => [! str_ends_with($a, '(unique)'), $a] <=> [! str_ends_with($b, '(unique)'), $b]);

        return $indexes;
    }
}
