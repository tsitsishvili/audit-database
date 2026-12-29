<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\LazyCollection;
use stdClass;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Database\Support\FilterRange;
use Tsitsishvili\ElasticAudit\Database\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;

/**
 * Performance metrics in a database table, one row per transaction or span: a column for each field a read filters,
 * sorts or aggregates on, and the whole record as JSON in `document`, which is what reads return. Times are stored in
 * UTC to the millisecond.
 *
 * @phpstan-import-type FunctionFigures from FunctionComparison
 */
final class DatabaseMetricsStore implements MetricsStore
{
    /**
     * The width in characters of each string column a filter or sort reads, as the migration creates them. Values are
     * cut to fit (the full value stays in `document`); change this map and the migration together.
     */
    public const COLUMN_WIDTHS = [
        'kind'         => 16,
        'type'         => 64,
        'name'         => 255,
        'outcome'      => 16,
        'service_name' => 128,
        'trace_id'     => 64,
        'profile_id'   => 64,
    ];

    /** Sortable record fields (the Elasticsearch store's list) and their columns. */
    private const SORT_COLUMNS = [
        '@timestamp'             => 'occurred_at',
        'name'                   => 'name',
        'type'                   => 'type',
        'outcome'                => 'outcome',
        'duration_ms'            => 'duration_ms',
        'transaction.span_count' => 'span_count',
    ];

    /** Filters that match a column exactly. */
    private const TERM_FILTERS = [
        'type'     => 'type',
        'outcome'  => 'outcome',
        'service'  => 'service_name',
        'trace_id' => 'trace_id',
    ];

    /** Types in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_TYPES = 20;

    /** Slowest names in the overview, as many as the Elasticsearch store lists. */
    private const OVERVIEW_SLOWEST = 10;

    /** A time bucket's totals before any slot is folded into it. */
    private const EMPTY_BUCKET = ['count' => 0, 'failures' => 0];

    /** The spans that measure application code: measured explicitly, or estimated from a profile. */
    private const FUNCTION_TYPES = [MetricData::TYPE_APP_FUNCTION, MetricData::TYPE_APP_FUNCTION_PROFILED];

    /** The figure of figures() each sort ranks functions by. SORT_P95 ranks by percentiles() instead. */
    private const FUNCTION_SORTS = [
        self::SORT_SELF    => 'self_total_ms',
        self::SORT_TOTAL   => 'total_ms',
        self::SORT_AVERAGE => 'avg_ms',
        self::SORT_CALLS   => 'hits',
    ];

    private readonly DocumentTable $documents;

    public function __construct(
        private readonly ConnectionInterface $connection,
        string $table,
    ) {
        $this->documents = new DocumentTable($connection, $table, self::SORT_COLUMNS);
    }

    public function writeMany(iterable $items): void
    {
        $rows = [];

        foreach ($items as $data) {
            $rows[] = $this->row($data);
        }

        $this->documents->upsert($rows);
    }

    public function overview(array $filters): MetricsOverview
    {
        // A from–to window that can't be charted is refused here, before any row is read; one that rows widen, by fill().
        $window = OverviewBuckets::fromFilters($filters);

        $total      = $failures = $profiled = 0;
        $durationMs = 0.0;
        $totals     = [];

        // Each slot's row is folded as it streams in, so nothing is kept per slot.
        foreach ($this->slots($filters) as $slot) {
            $start  = $window->bucketOf((int) $slot->slot_start);
            $bucket = $totals[$start] ?? self::EMPTY_BUCKET;

            $total += (int) $slot->hits;
            $failures += (int) $slot->failures;
            $profiled += (int) $slot->profiled;
            $durationMs += (float) $slot->duration_sum;

            $bucket['count'] += (int) $slot->hits;
            $bucket['failures'] += (int) $slot->failures;

            $totals[$start] = $bucket;
        }

        return new MetricsOverview(
            total: $total,
            failures: $failures,
            profiled: $profiled,
            averageMs: $total === 0 ? null : $durationMs / $total,
            p50Ms: $this->percentile($filters, 50, $total),
            p95Ms: $this->percentile($filters, 95, $total),
            p99Ms: $this->percentile($filters, 99, $total),
            byType: $this->byType($filters),
            slowest: $this->slowest($filters),
            buckets: self::buckets($window->fill($totals, self::EMPTY_BUCKET)),
        );
    }

    public function functions(array $filters, int $size = 10): array
    {
        $functions = [];

        foreach ($this->figures($filters, null, self::SORT_TOTAL, $size) as $name => $figures) {
            $functions[] = [
                'key'      => (string) $name,
                'count'    => $figures['count'],
                'avg_ms'   => $figures['avg_ms'],
                'max_ms'   => $figures['max_ms'],
                'total_ms' => $figures['total_ms'],
                'exact'    => $figures['exact'],
            ];
        }

        return $functions;
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        // FunctionComparison::rows() reads `trend` from one call only, the one for the requested window's top functions,
        // so the window before it and the lookups by name are aggregated without trends.
        return FunctionComparison::rows(
            fn (array $window, int $size, string $sort, ?array $include): array => $this->aggregate(
                $window,
                $size,
                $sort,
                $include,
                withTrends: $include === null && $window === $filters,
            ),
            $filters,
            $size,
            $minimumCalls,
            $sort,
        );
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->documents->page($this->filteredTransactions($filters), $page, $perPage, $sortField, $sortDir);
    }

    public function filterOptions(): array
    {
        $transactions = ['kind' => MetricData::KIND_TRANSACTION];

        // Capped as the Elasticsearch store caps them.
        return [
            'types'    => $this->documents->distinct('type', 50, $transactions),
            'services' => $this->documents->distinct('service_name', 100, $transactions),
        ];
    }

    public function trace(string $traceId): array
    {
        // Not through filtered(), which skips an empty value: an empty trace id must find nothing, not every row.
        $query = $this->documents->query()
            ->where('trace_id', ColumnWidth::cut($traceId, self::COLUMN_WIDTHS['trace_id']));

        return $this->documents->oldest($query, self::TRACE_DOCUMENT_LIMIT);
    }

    public function prune(): int
    {
        return $this->documents->prune();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filtered(array $filters): Builder
    {
        $query = $this->documents->query();

        foreach (self::TERM_FILTERS as $key => $column) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                // Cut like the stored copy, so a value longer than the column still finds its row.
                $query->where($column, ColumnWidth::cut((string) $filters[$key], self::COLUMN_WIDTHS[$column]));
            }
        }

        if (isset($filters['name']) && $filters['name'] !== '') {
            $name = ColumnWidth::cut((string) $filters['name'], self::COLUMN_WIDTHS['name']);

            // The database lowers both sides, so they fold alike: SQLite's lower() leaves non-ASCII letters as they are.
            $query->whereRaw(
                'lower('.$query->getGrammar()->wrap('name').") like lower(?) escape '!'",
                [self::contains($name)],
            );
        }

        if (isset($filters['min_duration']) && is_numeric($filters['min_duration'])) {
            $query->where('duration_ms', '>=', (float) $filters['min_duration']);
        }

        [$from, $to] = FilterRange::fromFilters($filters);

        if ($from !== null) {
            $query->where('occurred_at', '>=', DocumentTable::datetime($from));
        }

        if ($to !== null) {
            $query->where('occurred_at', '<=', DocumentTable::datetime($to));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filteredTransactions(array $filters): Builder
    {
        return $this->filtered($filters)->where('kind', MetricData::KIND_TRANSACTION);
    }

    /**
     * The spans of measured application code, only those of $names when it is a list.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $names
     */
    private function filteredFunctions(array $filters, ?array $names): Builder
    {
        $query = $this->filtered($filters)
            ->where('kind', MetricData::KIND_SPAN)
            ->whereIn('type', self::FUNCTION_TYPES);

        return $names === null ? $query : $query->whereIn('name', $names);
    }

    /**
     * The filtered transactions counted per 15-minute UTC slot, with their failures, those with a profile, and the sum
     * of their durations. One scan serves the overview's totals and its time buckets; the rows are streamed, because
     * there is one for every slot with transactions (see DatabaseHttpLogStore::slots()).
     *
     * @param  array<string, mixed>  $filters
     * @return LazyCollection<int, stdClass>
     */
    private function slots(array $filters): LazyCollection
    {
        $slot = OverviewBuckets::slotExpression($this->connection, 'occurred_at');

        return $this->filteredTransactions($filters)
            ->selectRaw("{$slot} as slot_start, count(*) as hits, sum(duration_ms) as duration_sum")
            ->selectRaw('sum(case when outcome = ? then 1 else 0 end) as failures', [MetricData::OUTCOME_FAILURE])
            ->selectRaw('count(profile_id) as profiled')
            ->groupByRaw($slot)
            ->cursor();
    }

    /**
     * A percentile of the transactions' durations by nearest rank: the value at rank ceil(percent * n / 100) among the
     * n durations in ascending order, read with one ordered query that skips to it.
     *
     * @param  array<string, mixed>  $filters
     */
    private function percentile(array $filters, int $percent, int $count): ?float
    {
        if ($count === 0) {
            return null;
        }

        $value = $this->filteredTransactions($filters)
            ->orderBy('duration_ms')
            ->offset(intdiv($percent * $count + 99, 100) - 1)
            ->value('duration_ms');

        return $value === null ? null : (float) $value;
    }

    /**
     * Transactions per type, the most frequent first, ties in type order.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{key: string, count: int}>
     */
    private function byType(array $filters): array
    {
        $types = [];

        foreach ($this->documents->counts($this->filteredTransactions($filters), 'type', self::OVERVIEW_TYPES) as $type => $count) {
            $types[] = ['key' => (string) $type, 'count' => $count];
        }

        return $types;
    }

    /**
     * The transaction names with the largest average duration, ties in name order.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{key: string, avg_ms: float}>
     */
    private function slowest(array $filters): array
    {
        return $this->filteredTransactions($filters)
            ->selectRaw('name, sum(duration_ms) / count(*) as avg_ms')
            ->groupBy('name')
            ->orderByDesc('avg_ms')
            ->orderBy('name')
            ->limit(self::OVERVIEW_SLOWEST)
            ->get()
            ->map(static fn (object $row): array => ['key' => (string) $row->name, 'avg_ms' => (float) $row->avg_ms])
            ->values()
            ->all();
    }

    /**
     * The overview's time buckets, from the totals of every bucket in the window.
     *
     * @param  array<string, array{count: int, failures: int}>  $totals  by bucket start, in order
     * @return list<MetricsOverviewBucket>
     */
    private static function buckets(array $totals): array
    {
        $buckets = [];

        foreach ($totals as $start => $bucket) {
            $buckets[] = new MetricsOverviewBucket(
                start: (string) $start,
                count: $bucket['count'],
                failures: $bucket['failures'],
                // A percentile per bucket would take a query per bucket; the latency chart hides the line when null.
                p95Ms: null,
            );
        }

        return $buckets;
    }

    /**
     * One window's figures per function for FunctionComparison: the top $size by $sort, or exactly the functions in
     * $include. Two queries, or three with trends, however many functions there are. Without trends each `trend` is
     * empty.
     *
     * @param  array<string, string>  $filters
     * @param  list<array-key>|null  $include  names read from array keys, where PHP turns a numeric one into an integer
     * @return array<string, FunctionFigures>
     */
    private function aggregate(array $filters, int $size, string $sort, ?array $include, bool $withTrends): array
    {
        if ($include === []) {
            return [];
        }

        // Built first, so a window that can't be charted is refused before any row is read.
        $window = $withTrends
            ? OverviewBuckets::fromFilters(['interval' => FunctionComparison::trendInterval($filters, $size)] + $filters)
            : null;
        $names = $include === null ? null : array_map(strval(...), $include);

        if ($names === null && $sort === self::SORT_P95) {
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
    private function figures(array $filters, ?array $names, string $sort, ?int $limit): array
    {
        $query = $this->filteredFunctions($filters, $names)
            ->selectRaw('name, count(*) as hits, sum(duration_ms) as total_ms, sum(duration_ms) / count(*) as avg_ms')
            // Zero when no call has its own time: PostgreSQL would sort a null sum above every number.
            ->selectRaw('max(duration_ms) as max_ms, coalesce(sum(self_ms), 0) as self_total_ms')
            ->selectRaw('min(type) as first_type, max(type) as last_type')
            ->groupBy('name')
            ->orderByDesc(self::FUNCTION_SORTS[$sort] ?? self::FUNCTION_SORTS[self::SORT_SELF])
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
     * Empty when the trends would hold more than FunctionComparison::MAX_TREND_POINTS points in all: a long window would
     * otherwise exhaust PHP's memory, which no caller can catch.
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

        // A row for every function in every slot it was called in, read one at a time so that PHP builds no object for
        // each at once. The MySQL and PostgreSQL drivers still buffer the whole result first.
        $rows = $this->filteredFunctions($filters, $names)
            ->selectRaw("name, {$slot} as slot_start, count(*) as hits")
            ->groupBy('name')
            ->groupByRaw($slot)
            ->cursor();

        foreach ($rows as $row) {
            $name  = (string) $row->name;
            $start = $window->bucketOf((int) $row->slot_start);

            // Without both a `from` and a `to` only the rows tell how long the window is, and each new bucket may widen it.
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
     * A LIKE pattern for values that contain $fragment. LIKE's wildcards in it, and `!`, the escape character the
     * pattern is used with, are escaped, so every character matches itself on all four databases.
     */
    private static function contains(string $fragment): string
    {
        return '%'.strtr($fragment, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    /**
     * The table row for a metric, with every column taken from the record so the record stays the one source. String
     * columns hold copies cut to their width and numbers clamped to what their column holds; the record in `document`
     * keeps every value whole.
     *
     * @return array<string, mixed>
     */
    private function row(MetricData $data): array
    {
        $record        = MetricRecord::fromData($data);
        $occurredAt    = CarbonImmutable::parse((string) $record['@timestamp'], 'UTC')->utc();
        $retentionDays = ColumnWidth::clamp($record['retention_days'], ColumnWidth::SMALL_INTEGER_MAX);

        return ColumnWidth::fit([
            'event_id'       => $record['event_id'],
            'occurred_at'    => DocumentTable::datetime($occurredAt),
            'kind'           => $record['kind'],
            'type'           => $record['type'],
            'name'           => $record['name'],
            'outcome'        => $record['outcome'],
            'service_name'   => $record['service']['name'],
            'trace_id'       => $record['trace']['id'],
            'duration_ms'    => self::number($record['duration_ms']) ?? 0.0,
            'span_count'     => ColumnWidth::clamp($record['transaction']['span_count'], ColumnWidth::INTEGER_MAX),
            'profile_id'     => $record['transaction']['profile_id'],
            'self_ms'        => self::number($record['code']['self_ms'] ?? null),
            'retention_days' => $retentionDays,
            'expires_at'     => $retentionDays === null ? null : DocumentTable::datetime($occurredAt->addDays($retentionDays)),
            'document'       => DocumentTable::document($record),
        ], self::COLUMN_WIDTHS);
    }

    /**
     * A value a double column holds on every supported database, or null: not every one of them holds INF or NAN in a
     * double column (MySQL refuses both), and one such number must not fail the whole batch.
     */
    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
