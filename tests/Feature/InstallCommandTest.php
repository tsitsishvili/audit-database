<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Console\Install\ComposerRequire;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * The installer in an application that installed only the database driver: the database is the one storage
 * installer, so the storage question lists the others as not installed, and every feature, Performance and PHP
 * profiles among them, is set up on the database with nothing to fetch.
 */
class InstallCommandTest extends TestCase
{
    private const CHECKLIST = 'Which features do you want to set up?';

    private const FEATURE_CHOICES = [
        'activity' => 'Activity logs   model changes and who made them',
        'http'     => 'HTTP logs       outgoing calls and incoming callbacks',
        'metrics'  => 'Performance     requests, queries, jobs (APM)',
        'profiles' => 'PHP profiles    part of Performance; needs Excimer or XHProf',
        'mcp'      => 'MCP server      ask Claude/ChatGPT; needs laravel/mcp',
    ];

    private const STORAGE = 'Which storage do you want to install?';

    private const STORAGE_CHOICES = [
        'elasticsearch' => 'Elasticsearch',
        'database'      => 'Database (installed)',
        'file'          => 'Log files',
    ];

    private const MIGRATE = 'Run php artisan migrate now?';

    /** The package's migrations without their dates, in name order. */
    private const MIGRATIONS = [
        'add_source_columns_to_audit_log_tables.php',
        'create_audit_activity_logs_table.php',
        'create_audit_http_logs_table.php',
        'create_audit_metrics_table.php',
        'create_audit_profiles_table.php',
    ];

    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_metrics_offered_without_needing_elasticsearch(): void
    {
        $this->skipWithoutEnvWriter();

        // Nothing more is ticked, so the installed database is the one storage and nothing is fetched.
        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['activity'], self::FEATURE_CHOICES)
            ->expectsChoice(self::STORAGE, [], self::STORAGE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'no')
            ->expectsOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('database', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertSame('false', $env['HTTP_LOGS_ENABLED']);
        // The checklist writes the switch of every feature it showed.
        $this->assertSame('false', $env['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('false', $env['ELASTIC_AUDIT_PROFILES_ENABLED']);
    }

    public function test_metrics_flags_use_the_database(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--profiles' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('database', $env['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_PROFILES_ENABLED']);
        $this->assertSame([], $this->app->make(ComposerRequire::class)->runs);
    }

    public function test_all_sets_up_the_offered_features_without_the_elasticsearch_installer(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--all' => true, '--no-interaction' => true])->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('true', $env['HTTP_LOGS_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_MCP_ENABLED']);
        $this->assertSame('database', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertSame('database', $env['HTTP_LOGS_DRIVER']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_PROFILES_ENABLED']);
        $this->assertSame('database', $env['ELASTIC_AUDIT_METRICS_DRIVER']);
        $this->assertFileExists(config_path('elastic_audit_metrics.php'));
        $this->assertFileDoesNotExist(config_path('log_elasticsearch.php'));
        $this->assertSame([], $this->app->make(ComposerRequire::class)->runs);
    }

    public function test_http_logs_on_the_database_without_interaction(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true])
            ->expectsOutputToContain('php artisan migrate')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('database', $env['HTTP_LOGS_DRIVER']);
        $this->assertArrayNotHasKey('ACTIVITY_LOGS_DRIVER', $env);
        $this->assertFileExists(config_path('audit_database.php'));
        $this->assertFileDoesNotExist(config_path('log_elasticsearch.php'));
        $this->assertSame(
            self::MIGRATIONS,
            collect($this->migrations())->map(fn (string $file): string => substr($file, 18))->sort()->values()->all(),
        );
    }

    public function test_rerun_does_not_duplicate_migrations(): void
    {
        $install = ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true];

        $this->artisan('elastic-audit:install', $install)->assertSuccessful();
        $published = $this->migrations();
        $this->assertCount(5, $published);
        // vendor:publish dates each migration it copies, so a later run gives the copies other names.
        $this->travel(1)->hours();

        $rerun = $this->artisan('elastic-audit:install', $install);

        foreach ($published as $migration) {
            $rerun->expectsOutputToContain('Kept '.database_path('migrations/'.$migration));
        }

        $rerun->assertSuccessful()->run();

        $this->assertSame($published, $this->migrations());
    }

    public function test_rerun_adds_only_the_migration_the_application_does_not_have(): void
    {
        // An application that published the two create migrations before the source columns existed.
        $had = ['2026_12_17_090000_create_audit_http_logs_table.php', '2026_12_17_090001_create_audit_activity_logs_table.php'];
        mkdir(database_path('migrations'), recursive: true);

        foreach (['2026_12_16_000000_create_audit_http_logs_table.php', '2026_12_16_000001_create_audit_activity_logs_table.php'] as $i => $file) {
            copy(__DIR__.'/../../database/migrations/'.$file, database_path('migrations/'.$had[$i]));
        }

        $this->travelTo('2027-01-15 12:00:00');

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true])
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$had[0]))
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$had[1]))
            ->expectsOutputToContain('Published '.database_path('migrations/2027_01_15_'))
            ->assertSuccessful();

        $migrations = $this->migrations();

        // The new ones are dated after the two they follow, so the one that alters those tables also runs after them on
        // an empty database.
        $this->assertCount(5, $migrations);
        $this->assertSame($had, array_slice($migrations, 0, 2));
        $this->assertSame(
            ['add_source_columns_to_audit_log_tables.php', 'create_audit_metrics_table.php', 'create_audit_profiles_table.php'],
            array_map(fn (string $file): string => substr($file, 18), array_slice($migrations, 2)),
        );
    }

    public function test_a_storage_installed_for_another_environment_is_published_but_not_set_up(): void
    {
        $this->useMemoryDatabase();

        $this->artisan('elastic-audit:install', ['--mcp' => true, '--storage' => ['database'], '--no-interaction' => true])
            ->expectsOutputToContain('Database is installed but not used in this environment')
            ->doesntExpectOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $this->assertFileExists(config_path('audit_database.php'));
        $this->assertSame(
            self::MIGRATIONS,
            collect($this->migrations())->map(fn (string $file): string => substr($file, 18))->sort()->values()->all(),
        );
        $this->assertFalse(Schema::hasTable('audit_activity_logs'));
        $this->assertSame([], $this->app->make(ComposerRequire::class)->runs);
    }

    public function test_activity_logs_on_the_database_interactively(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useMemoryDatabase();
        config(['http_logs.enabled' => false]);

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], self::STORAGE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'yes')
            ->expectsOutputToContain('Activity logs table [audit_activity_logs] has the expected columns.')
            ->doesntExpectOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ACTIVITY_LOGS_DRIVER']);
        $this->assertTrue(Schema::hasTable('audit_activity_logs'));
    }

    public function test_failed_migrate_exits_with_one_and_lists_what_is_left(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useMemoryDatabase();
        config(['http_logs.enabled' => false, 'audit_database.connection' => 'missing']);

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::STORAGE, [], self::STORAGE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'yes')
            ->expectsOutputToContain('Database connection [missing] not configured.')
            ->expectsOutputToContain('Stopped the database steps.')
            ->expectsOutputToContain("What's left:")
            ->expectsOutputToContain('php artisan migrate')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->expectsOutputToContain('ActivityLoggable')
            ->assertExitCode(1);

        $this->assertSame('database', $this->env('.env')['ACTIVITY_LOGS_DRIVER']);
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/audit-database-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useDatabasePath($this->directory.'/database');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
    }

    /** An empty in-memory database as the default connection, for runs that migrate. */
    private function useMemoryDatabase(): void
    {
        config([
            'database.connections.install' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default'             => 'install',
        ]);
    }

    /** @return list<string> the published migration files, in the order they run */
    private function migrations(): array
    {
        return array_map('basename', glob(database_path('migrations/*.php')) ?: []);
    }

    /** @return array<string, string|null> */
    private function env(string $file): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/'.$file));
    }

    private function skipWithoutEnvWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }
}
