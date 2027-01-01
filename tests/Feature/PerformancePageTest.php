<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Database\DatabaseMetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * A Performance page of the core's dashboard on this driver's store, through the application's routes.
 */
class PerformancePageTest extends TestCase
{
    use UsesAuditDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Dashboard::auth(static fn (): bool => true);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);

        parent::tearDown();
    }

    public function test_the_overview_shows_the_figures_of_the_rows_in_the_table(): void
    {
        $store = $this->app->make(MetricsStore::class);
        $this->assertInstanceOf(DatabaseMetricsStore::class, $store);

        $timestamp = now('UTC')->subMinutes(5)->format('Y-m-d\TH:i:s.v\Z');

        $store->writeMany(array_map(
            static fn (float $ms): MetricData => LogDataFactory::metric(['name' => 'GET /from-the-table', 'durationMs' => $ms, 'timestamp' => $timestamp]),
            [111.0, 222.0, 777.0],
        ));

        // 777 is the 95th percentile and 370 the average, as the database works them out.
        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('GET /from-the-table')
            ->assertSee('777 ms')
            ->assertSee('370 ms')
            ->assertDontSee('Failed to query');
    }

    public function test_the_overview_reports_a_missing_table_without_failing(): void
    {
        Schema::connection($this->auditConnection)->drop('audit_metrics');

        $this->get(route('elastic-audit-metrics.overview', [], false))
            ->assertOk()
            ->assertSee('Failed to query the audit log store.')
            ->assertDontSee('audit_metrics');
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.enabled', true);
        $app['config']->set('elastic_audit_metrics.driver', 'database');
    }
}
