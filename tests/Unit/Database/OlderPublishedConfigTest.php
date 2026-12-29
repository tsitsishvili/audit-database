<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseHealthCheck;
use Tsitsishvili\ElasticAudit\Support\HealthReport;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * An application whose `config/audit_database.php` was published before the performance tables existed. Laravel merges
 * only a config's top level, so its `tables` replaces the package's, and the new names come from each caller's default.
 */
final class OlderPublishedConfigTest extends TestCase
{
    use UsesAuditDatabase;

    public function test_the_performance_tables_get_their_default_names(): void
    {
        $this->assertSame(['http_logs', 'activity_logs'], array_keys(config('audit_database.tables')));

        // The migrations ran with this config before the test.
        $schema = Schema::connection($this->auditConnection);
        $this->assertTrue($schema->hasTable('audit_metrics'));
        $this->assertTrue($schema->hasTable('audit_profiles'));

        $metric  = LogDataFactory::metric();
        $profile = LogDataFactory::profile();

        $this->app->make(MetricsStore::class)->writeMany([$metric]);
        $this->app->make(ProfileStore::class)->write($profile);

        $audit = DB::connection($this->auditConnection);
        $this->assertSame([$metric->eventId], $audit->table('audit_metrics')->pluck('event_id')->all());
        $this->assertSame([$profile->profileId], $audit->table('audit_profiles')->pluck('profile_id')->all());

        $report = new HealthReport;
        $this->app->make(DatabaseHealthCheck::class)->run($report, false);
        $messages = array_column($report->checks(), 'message');

        $this->assertContains('Metrics table [audit_metrics] has the expected columns.', $messages);
        $this->assertContains('Profiles table [audit_profiles] has the expected columns.', $messages);
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Set before the provider merges the package's config, as an application's own file is.
        $app['config']->set('audit_database', [
            'connection' => null,
            'tables'     => ['http_logs' => 'audit_http_logs', 'activity_logs' => 'audit_activity_logs'],
        ]);
        $app['config']->set('elastic_audit_metrics.enabled', true);
        $app['config']->set('elastic_audit_metrics.driver', 'database');
        $app['config']->set('elastic_audit_metrics.profiles.enabled', true);
    }
}
