<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/**
 * The installer in an application that installed only the database driver: the database is the one storage
 * installer, so the storage question is skipped and the Elasticsearch-only features are not offered.
 */
class InstallCommandTest extends TestCase
{
    private const CHECKLIST = 'Which features do you want to set up?';

    private const FEATURE_CHOICES = [
        'activity' => 'Activity logs   model changes and who made them',
        'http'     => 'HTTP logs       outgoing calls and incoming callbacks',
        'mcp'      => 'MCP server      ask Claude/ChatGPT; needs laravel/mcp',
    ];

    private const MIGRATE = 'Run php artisan migrate now?';

    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_metrics_not_offered_without_the_elasticsearch_installer(): void
    {
        $this->skipWithoutEnvWriter();

        // One installer, so no storage question; an unexpected question fails the test.
        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['activity'], self::FEATURE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'no')
            ->expectsOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('database', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertSame('false', $env['HTTP_LOGS_ENABLED']);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $env);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_PROFILES_ENABLED', $env);
    }

    public function test_metrics_flags_fail_without_the_elasticsearch_installer(): void
    {
        $this->artisan('elastic-audit:install', ['--activity' => true, '--profiles' => true, '--no-interaction' => true])
            ->expectsOutput('Performance and PHP profiles are stored only in Elasticsearch. Install it with composer require tsitsishvili/audit-elasticsearch, or leave out --metrics and --profiles.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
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
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $env);
        $this->assertFileDoesNotExist(config_path('elastic_audit_metrics.php'));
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
            ['create_audit_activity_logs_table.php', 'create_audit_http_logs_table.php'],
            collect($this->migrations())->map(fn (string $file): string => substr($file, 18))->sort()->values()->all(),
        );
    }

    public function test_rerun_does_not_duplicate_migrations(): void
    {
        $install = ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true];

        $this->artisan('elastic-audit:install', $install)->assertSuccessful();
        $published = $this->migrations();
        $this->assertCount(2, $published);
        // vendor:publish dates each migration it copies, so a later run gives the copies other names.
        $this->travel(1)->hours();

        $this->artisan('elastic-audit:install', $install)
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$published[0]))
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$published[1]))
            ->assertSuccessful();

        $this->assertSame($published, $this->migrations());
    }

    public function test_activity_logs_on_the_database_interactively(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useMemoryDatabase();
        config(['http_logs.enabled' => false]);

        $this->artisan('elastic-audit:install', ['--activity' => true])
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
