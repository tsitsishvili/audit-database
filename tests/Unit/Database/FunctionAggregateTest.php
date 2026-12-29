<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseMetricsStore;
use Tsitsishvili\ElasticAudit\Database\Support\FunctionAggregate;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * How many rows the aggregate lets a database return for its trends. Its figures are tested through the metrics store.
 */
final class FunctionAggregateTest extends TestCase
{
    use UsesAuditDatabase;

    /**
     * @param  list<int>  $importTrend
     * @param  list<int>  $exportTrend
     */
    #[DataProvider('rowLimits')]
    public function test_trends_are_left_out_when_their_query_returns_more_rows_than_the_limit(int $limit, array $importTrend, array $exportTrend): void
    {
        // Four rows, one per function and 15-minute slot: three for the import and one for the export.
        (new DatabaseMetricsStore($this->audit(), 'audit_metrics'))->writeMany([
            $this->measured('import', 10.0, '10:01'),
            $this->measured('import', 30.0, '10:02'),
            $this->measured('import', 20.0, '10:31'),
            $this->measured('import', 20.0, '11:01'),
            $this->measured('export', 5.0, '10:01'),
        ]);

        $aggregate = new FunctionAggregate($this->audit(), fn (): Builder => $this->audit()->table('audit_metrics'), $limit);

        $this->audit()->enableQueryLog();

        try {
            $functions = $aggregate->aggregate(
                ['from' => '2026-12-16T10:00', 'to' => '2026-12-16T11:59', 'timezone' => 'UTC', 'interval' => '1h'],
                50,
                MetricsStore::SORT_TOTAL,
                null,
                withTrends: true,
            );

            $trendQueries = array_values(array_filter(
                array_column($this->audit()->getQueryLog(), 'query'),
                static fn (string $query): bool => str_contains($query, 'slot_start'),
            ));
        } finally {
            $this->audit()->disableQueryLog();
            $this->audit()->flushQueryLog();
        }

        // The database stops one row past the limit: the drivers buffer all it returns before PHP can count it.
        $this->assertCount(1, $trendQueries);
        $this->assertStringEndsWith(' limit '.($limit + 1), $trendQueries[0]);

        $this->assertSame($importTrend, array_column($functions['import']['trend'], 'count'));
        $this->assertSame($exportTrend, array_column($functions['export']['trend'], 'count'));

        $this->assertSame(
            ['count' => 4, 'avg_ms' => 20.0, 'max_ms' => 30.0, 'total_ms' => 80.0, 'self_ms' => 0.0, 'exact' => true, 'p75_ms' => 20.0, 'p95_ms' => 30.0],
            array_diff_key($functions['import'], ['trend' => true]),
        );
        $this->assertSame([1, 5.0], [$functions['export']['count'], $functions['export']['p95_ms']]);
    }

    /**
     * @return array<string, array{int, list<int>, list<int>}>
     */
    public static function rowLimits(): array
    {
        return [
            'exactly at the limit' => [4, [3, 1], [1, 0]],
            'one row over it'      => [3, [], []],
        ];
    }

    private function measured(string $name, float $durationMs, string $time): MetricData
    {
        return LogDataFactory::metric([
            'kind'       => MetricData::KIND_SPAN,
            'type'       => MetricData::TYPE_APP_FUNCTION,
            'name'       => $name,
            'durationMs' => $durationMs,
            'timestamp'  => "2026-12-16T{$time}:00.000Z",
        ]);
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
