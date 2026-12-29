<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use LogicException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Database\Support\FilterRange;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;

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

    private readonly DocumentTable $documents;

    public function __construct(ConnectionInterface $connection, string $table)
    {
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
        throw new LogicException('The metrics overview is not implemented yet.');
    }

    public function functions(array $filters, int $size = 10): array
    {
        throw new LogicException('The slowest functions are not implemented yet.');
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        throw new LogicException('The function statistics and their comparison are not implemented yet.');
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        $query = $this->filtered($filters)->where('kind', MetricData::KIND_TRANSACTION);

        return $this->documents->page($query, $page, $perPage, $sortField, $sortDir);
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
     * A value a double column holds on every supported database, or null: MySQL and PostgreSQL's JSON have no INF or
     * NAN, and one such number must not fail the whole batch.
     */
    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }
}
