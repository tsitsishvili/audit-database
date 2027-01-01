<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;

/**
 * The figures of measured application code, aggregated per function name in the database: calls and durations, exact
 * percentiles, and calls per time bucket. The metrics store gives it the query for its filters.
 *
 * @phpstan-import-type FunctionFigures from FunctionComparison
 */
final class FunctionAggregate
{
    /**
     * The most rows the trend query may return, one per function and 15-minute slot with calls. The MySQL and
     * PostgreSQL drivers hold the whole result in PHP's memory, and a year of busy functions is millions of rows that
     * fold into few enough points. Measured on MySQL 8.0: 500,000 rows of names 255 single-byte characters long needed
     * 145 MB, more than PHP's default limit of 128 MB, and 250,000 needed 73 MB. Names that long in a script of several
     * bytes a character need up to almost four times as much, so for them this many rows can still pass that limit.
     */
    public const MAX_TREND_ROWS = 250_000;

    /** The spans that measure application code: measured explicitly, or estimated from a profile. */
    private const FUNCTION_TYPES = [MetricData::TYPE_APP_FUNCTION, MetricData::TYPE_APP_FUNCTION_PROFILED];

    /** The figure of figures() each sort ranks functions by. SORT_P95 ranks by percentiles() instead. */
    private const FUNCTION_SORTS = [
        MetricsStore::SORT_SELF    => 'self_total_ms',
        MetricsStore::SORT_TOTAL   => 'total_ms',
        MetricsStore::SORT_AVERAGE => 'avg_ms',
        MetricsStore::SORT_CALLS   => 'hits',
    ];

    /**
     * @param  Closure(array<string, mixed>): Builder  $filtered  a query for the metrics rows the filters select
     * @param  int  $maxTrendRows  lowered by tests
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly Closure $filtered,
        private readonly int $maxTrendRows = self::MAX_TREND_ROWS,
    ) {}

    /**
     * One window's figures per function for FunctionComparison: the top $size by $sort, or exactly the functions in
     * $include. Two queries, or three with trends, however many functions there are. Without trends each `trend` is
     * empty.
     *
     * @param  array<string, string>  $filters
     * @param  list<array-key>|null  $include  names read from array keys, where PHP turns a numeric one into an integer
     * @return array<string, FunctionFigures>
     */
    public function aggregate(array $filters, int $size, string $sort, ?array $include, bool $withTrends): array
    {
        if ($include === []) {
            return [];
        }

        // Built first, so a window that can't be charted is refused before any row is read.
        $window = $withTrends
            ? OverviewBuckets::fromFilters(['interval' => FunctionComparison::trendInterval($filters, $size)] + $filters)
            : null;
        $names = $include === null ? null : array_map(strval(...), $include);

        if ($names === null && $sort === MetricsStore::SORT_P95) {
            // Only the percentiles can rank by p95, so they pick the names and the figures follow.
            $percentiles = $this->percentiles($filters, null, $size);
            $names       = array_map(strval(...), array_keys($percentiles));
            $figures     = $names === [] ? [] : $this->figures($filters, $names, $sort, $size);
        } else {
            $figures     = $this->figures($filters, $names, $sort, $names === null ? $size : null);
            $names       = array_map(strval(...), array_keys($figures));
            $percentiles = $names === [] ? [] : $this->percentiles($filters, $names, null);
        }

        $trends    = $names === [] || $window === null ? [] : $this->trends($filters, $names, $window);
        $functions = [];

        // In rank order, which FunctionComparison keeps among equals.
        foreach ($names as $name) {
            // Rows pruned between the queries can leave a function in one result and not in another.
            if (isset($figures[$name], $percentiles[$name])) {
                $functions[$name] = $figures[$name] + $percentiles[$name] + ['trend' => $trends[$name] ?? []];
            }
        }

        return $functions;
    }

    /**
     * The grouped figures per function name, largest $sort first, ties in name order: of the first $limit functions,
     * or of all when it is null.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $names
     * @return array<string, array{count: int, avg_ms: float, max_ms: float, total_ms: float, self_ms: float, exact: bool}>
     */
    public function figures(array $filters, ?array $names, string $sort, ?int $limit): array
    {
        $query = $this->filteredFunctions($filters, $names)
            ->selectRaw('name, count(*) as hits, sum(duration_ms) as total_ms, sum(duration_ms) / count(*) as avg_ms')
            // Zero when no call has its own time: PostgreSQL would sort a null sum above every number.
            ->selectRaw('max(duration_ms) as max_ms, coalesce(sum(self_ms), 0) as self_total_ms')
            ->selectRaw('min(type) as first_type, max(type) as last_type')
            ->groupBy('name')
            ->orderByDesc(self::FUNCTION_SORTS[$sort] ?? self::FUNCTION_SORTS[MetricsStore::SORT_SELF])
            ->orderBy('name');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $figures = [];

        foreach ($query->get() as $row) {
            $figures[(string) $row->name] = [
                'count'    => (int) $row->hits,
                'avg_ms'   => (float) $row->avg_ms,
                'max_ms'   => (float) $row->max_ms,
                'total_ms' => (float) $row->total_ms,
                'self_ms'  => (float) $row->self_total_ms,
                // Exact only when every call was measured explicitly.
                'exact' => $row->first_type === MetricData::TYPE_APP_FUNCTION && $row->last_type === MetricData::TYPE_APP_FUNCTION,
            ];
        }

        return $figures;
    }

    /**
     * The 75th and 95th percentile duration per function name by nearest rank, largest p95 first, ties in name order:
     * of the first $limit functions, or of all when it is null. The smallest duration at or past rank
     * ceil(percent * n / 100) is the one at that rank.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $names
     * @return array<string, array{p75_ms: float, p95_ms: float}>
     */
    private function percentiles(array $filters, ?array $names, ?int $limit): array
    {
        $ranked = $this->filteredFunctions($filters, $names)
            ->select('name', 'duration_ms')
            ->selectRaw('row_number() over (partition by name order by duration_ms) as rn')
            ->selectRaw('count(*) over (partition by name) as n');

        $query = $ranked->newQuery()
            ->fromSub($ranked, 'ranked')
            ->select('name')
            ->selectRaw('min(case when rn * 100 >= 75 * n then duration_ms end) as p75')
            ->selectRaw('min(case when rn * 100 >= 95 * n then duration_ms end) as p95')
            ->groupBy('name')
            ->orderByDesc('p95')
            ->orderBy('name');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $percentiles = [];

        foreach ($query->get() as $row) {
            $percentiles[(string) $row->name] = ['p75_ms' => (float) $row->p75, 'p95_ms' => (float) $row->p95];
        }

        return $percentiles;
    }

    /**
     * The calls of each named function per bucket of the window. The functions share one window, so without both a
     * `from` and a `to` every trend runs from the first bucket any of them was called in to the last.
     *
     * Empty when the trends would hold more than FunctionComparison::MAX_TREND_POINTS points in all, or when their query
     * returns more than MAX_TREND_ROWS rows: a long window would otherwise exhaust PHP's memory, which no caller can
     * catch.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $names
     * @return array<string, list<array{at: string, p75_ms: null, count: int}>>
     */
    private function trends(array $filters, array $names, OverviewBuckets $window): array
    {
        $tooLong = static fn (): bool => count($names) * $window->count() > FunctionComparison::MAX_TREND_POINTS;

        if ($tooLong()) {
            return [];
        }

        $slot  = OverviewBuckets::slotExpression($this->connection, 'occurred_at');
        $calls = $totals = $trends = [];
        $read  = 0;

        // A row for every function in every slot it was called in, read one at a time so that PHP builds no object for
        // each at once. The MySQL and PostgreSQL drivers still buffer the whole result first, so the query stops one row
        // past the limit. Which rows it returns then does not matter, because none is used.
        $rows = $this->filteredFunctions($filters, $names)
            ->selectRaw("name, {$slot} as slot_start, count(*) as hits")
            ->groupBy('name')
            ->groupByRaw($slot)
            ->limit($this->maxTrendRows + 1)
            ->cursor();

        foreach ($rows as $row) {
            if (++$read > $this->maxTrendRows) {
                return [];
            }

            $name  = (string) $row->name;
            $start = $window->bucketOf((int) $row->slot_start);

            // Each new bucket may widen the window: without both a `from` and a `to` only the rows tell how long it is, and
            // one that ends on a bare date takes in rows of that day past its last bucket.
            if (! isset($totals[$start]) && $tooLong()) {
                return [];
            }

            $calls[$name][$start] = ($calls[$name][$start] ?? 0) + (int) $row->hits;
            $totals[$start]       = 0;
        }

        $starts = array_keys($window->fill($totals, 0));

        foreach ($names as $name) {
            $trends[$name] = array_map(static fn (string $start): array => [
                'at' => $start,
                // As in the overview, a percentile per bucket is not computed.
                'p75_ms' => null,
                'count'  => $calls[$name][$start] ?? 0,
            ], $starts);
        }

        return $trends;
    }

    /**
     * The spans of measured application code, only those of $names when it is a list.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $names
     */
    private function filteredFunctions(array $filters, ?array $names): Builder
    {
        $query = ($this->filtered)($filters)
            ->where('kind', MetricData::KIND_SPAN)
            ->whereIn('type', self::FUNCTION_TYPES);

        return $names === null ? $query : $query->whereIn('name', $names);
    }
}
