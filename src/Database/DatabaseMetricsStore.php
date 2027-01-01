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
use Tsitsishvili\ElasticAudit\Database\Support\FunctionAggregate;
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

    private readonly DocumentTable $documents;

    private readonly FunctionAggregate $functions;

    public function __construct(
        private readonly ConnectionInterface $connection,
        string $table,
    ) {
        $this->documents = new DocumentTable($connection, $table, self::SORT_COLUMNS);
        $this->functions = new FunctionAggregate($connection, $this->filtered(...));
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

        $percentiles = $this->percentiles($filters, $total);

        return new MetricsOverview(
            total: $total,
            failures: $failures,
            profiled: $profiled,
            averageMs: $total === 0 ? null : $durationMs / $total,
            p50Ms: $percentiles['p50'],
            p95Ms: $percentiles['p95'],
            p99Ms: $percentiles['p99'],
            byType: $this->byType($filters),
            slowest: $this->slowest($filters),
            buckets: self::buckets($window->fill($totals, self::EMPTY_BUCKET)),
        );
    }

    public function functions(array $filters, int $size = 10): array
    {
        $functions = [];

        foreach ($this->functions->figures($filters, null, self::SORT_TOTAL, $size) as $name => $figures) {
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
            fn (array $window, int $size, string $sort, ?array $include): array => $this->functions->aggregate(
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
     * The 50th, 95th and 99th percentile of the transactions' durations by nearest rank: the values at rank
     * ceil(percent * n / 100) among the n durations in ascending order, read with one query that ranks them once. An
     * ordered query per percentile that skips to its rank takes MariaDB seconds on a large window.
     *
     * @param  array<string, mixed>  $filters
     * @return array{p50: ?float, p95: ?float, p99: ?float}
     */
    private function percentiles(array $filters, int $count): array
    {
        $row = null;

        if ($count > 0) {
            $ranks  = array_map(static fn (int $percent): int => intdiv($percent * $count + 99, 100), [50, 95, 99]);
            $ranked = $this->filteredTransactions($filters)
                ->select('duration_ms')
                ->selectRaw('row_number() over (order by duration_ms) as rn');

            $row = $ranked->newQuery()
                ->fromSub($ranked, 'ranked')
                ->selectRaw('min(case when rn = ? then duration_ms end) as p50', [$ranks[0]])
                ->selectRaw('min(case when rn = ? then duration_ms end) as p95', [$ranks[1]])
                ->selectRaw('min(case when rn = ? then duration_ms end) as p99', [$ranks[2]])
                ->whereIn('rn', $ranks)
                ->first();
        }

        // Null without transactions, and at a rank that rows pruned since the count have left empty.
        return [
            'p50' => isset($row->p50) ? (float) $row->p50 : null,
            'p95' => isset($row->p95) ? (float) $row->p95 : null,
            'p99' => isset($row->p99) ? (float) $row->p99 : null,
        ];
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
