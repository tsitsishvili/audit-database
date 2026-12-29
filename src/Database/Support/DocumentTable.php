<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use JsonException;

/**
 * The operations the database stores run on their table and that don't depend on the kind of record: upserts by the
 * key column (`event_id`, or `profile_id` for profiles), paged, sorted and oldest-first reads, lookup by key, distinct
 * values, counts per value and pruning.
 *
 * The table has an auto-increment `id`, a unique key column, `occurred_at` and `expires_at` in UTC to the millisecond,
 * a column for each field a filter or sort reads, and the whole record as JSON text in `document`, which is what reads
 * return. A store builds the rows and the filtered queries; this class runs them.
 */
final class DocumentTable
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    /**
     * The most levels of arrays a record may nest and still be stored whole. The core decodes an HTTP body up to 511
     * levels deep and a record holds it two levels down, which json_encode() refuses unless it is given a depth. This
     * one is the Elasticsearch driver's, which is all its server takes, so both store the same records whole.
     */
    public const MAX_DEPTH = 1000;

    /** json_decode() needs a depth one more than json_encode()'s to take the same value. */
    private const DECODE_DEPTH = self::MAX_DEPTH + 1;

    /** The levels kept of a record that could not be stored whole. */
    private const KEPT_DEPTH = 64;

    private const TOO_DEEP = '[removed by audit-database: nested more than 64 levels deep]';

    private const MAX_PER_PAGE = 200;

    /** Rows per upsert statement. */
    private const WRITE_CHUNK_ROWS = 500;

    /** Encoded documents per upsert statement, kept well under MySQL's default max_allowed_packet. */
    private const WRITE_CHUNK_BYTES = 4 * 1024 * 1024;

    /** Rows deleted per prune statement, so no single delete holds its locks for long. */
    private const PRUNE_BATCH = 1000;

    /** The same encoding the Elasticsearch client sends documents with. */
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * @param  array<string, string>  $sortColumns  sortable record fields and the columns they sort by
     * @param  string  $key  the unique column a record is written and found by, returned as `_id`
     */
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table,
        private readonly array $sortColumns,
        private readonly string $key = 'event_id',
    ) {}

    /**
     * A record as the `document` column holds it, which hit() can always read. One that JSON can't hold as it is,
     * because it nests deeper than MAX_DEPTH or holds INF or NAN, loses only those parts: what lies past KEPT_DEPTH
     * levels becomes a note, and the numbers become their names. Its row is written like any other, with the columns
     * the record gives it, so such a record keeps neither itself nor the rows written with it out of the table.
     *
     * @param  array<string, mixed>  $record
     */
    public static function document(array $record): string
    {
        try {
            return json_encode($record, self::JSON_FLAGS, self::MAX_DEPTH);
        } catch (JsonException) {
            // PARTIAL_OUTPUT wins over THROW: anything else JSON has no form for is stored as null.
            return json_encode(self::reduced($record, self::KEPT_DEPTH), self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR, self::MAX_DEPTH);
        }
    }

    /**
     * A time as the datetime columns hold it: UTC to the millisecond.
     */
    public static function datetime(CarbonImmutable $time): string
    {
        return $time->utc()->format('Y-m-d H:i:s.v');
    }

    public function query(): Builder
    {
        return $this->connection->table($this->table);
    }

    /**
     * Writes rows, replacing any with the same key, in statements of at most WRITE_CHUNK_ROWS rows and
     * WRITE_CHUNK_BYTES of documents. Every row has the same columns, the key and `document` among them.
     *
     * @param  iterable<array<string, mixed>>  $rows
     *
     * @throws WriteFailed
     */
    public function upsert(iterable $rows): void
    {
        $unique = [];

        foreach ($rows as $row) {
            // One statement can't upsert the same key twice; the last copy wins, as a re-index would.
            $unique[$row[$this->key]] = $row;
        }

        foreach ($this->chunks(array_values($unique)) as $chunk) {
            try {
                $this->query()->upsert($chunk, [$this->key], array_values(array_diff(array_keys($chunk[0]), [$this->key])));
            } catch (QueryException $e) {
                // The driver's own error, as the framework's connection asks about it: the QueryException's message
                // quotes the rows, and a record that mentions a deadlock is not one.
                $cause = $e->getPrevious() ?? $e;

                throw WriteFailed::for(
                    $this->table,
                    $e::class,
                    $e->errorInfo[0] ?? null,
                    $e->errorInfo[1] ?? null,
                    $this->causedByLostConnection($cause),
                    $this->causedByConcurrencyError($cause),
                );
            }
        }
    }

    /**
     * A page of the records a filtered query selects, sorted by a record field, and how many it selects in all.
     *
     * `perPage` is capped at MAX_PER_PAGE, as the Elasticsearch stores cap it. Ties are broken newest first.
     *
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function page(Builder $filtered, int $page, int $perPage, string $sortField, string $sortDir): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        // An unknown field falls back to newest first, whatever direction came with it.
        $known     = isset($this->sortColumns[$sortField]);
        $column    = $known ? $this->sortColumns[$sortField] : 'occurred_at';
        $direction = $known && in_array($sortDir, ['asc', 'desc'], true) ? $sortDir : 'desc';

        $query = clone $filtered;
        $total = (clone $query)->count();

        if ($column === 'occurred_at') {
            $query->orderBy('occurred_at', $direction);
        } else {
            // Rows without a value come last in both directions, as Elasticsearch sorts missing values.
            $query->orderByRaw($query->getGrammar()->wrap($column).' is null')
                ->orderBy($column, $direction)
                ->orderByDesc('occurred_at');
        }

        // The sort carries only ids, and the page's documents are read after it. Sorting rows with their documents
        // makes MySQL 8 fail with "Out of sort memory" once documents are large, and costs every database more.
        $ids = $query->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->pluck('id')
            ->all();

        return ['hits' => $this->hits($ids), 'total' => $total];
    }

    /**
     * The first records a filtered query selects, oldest first, ties in the order they were first written, and how
     * many it selects in all.
     *
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function oldest(Builder $filtered, int $limit): array
    {
        $query = clone $filtered;
        $total = (clone $query)->count();

        // Ids first, documents after, for the reason page() gives.
        $ids = $query->orderBy('occurred_at')->orderBy('id')->limit($limit)->pluck('id')->all();

        return ['hits' => $this->hits($ids), 'total' => $total];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $row = $this->query()->where($this->key, $id)->first([$this->key, 'document']);

        return $row === null ? null : $this->hit($row);
    }

    /**
     * Distinct values of a column for the filter dropdowns, in order, without nulls, at most $limit of them.
     *
     * @param  array<string, string>  $where  column => value the rows must hold
     * @return list<string>
     */
    public function distinct(string $column, int $limit, array $where = []): array
    {
        $values = $this->connection instanceof Connection && $this->connection->getDriverName() === 'pgsql'
            ? $this->skipScan($column, $limit, $where)
            : $this->query()->where($where)->whereNotNull($column)->distinct()->orderBy($column)->limit($limit)->pluck($column)->all();

        return array_values(array_map(static fn (mixed $value): string => (string) $value, $values));
    }

    /**
     * The $filtered rows counted per value of a column, without nulls: the $limit most frequent values, ties in value
     * order as Elasticsearch's terms aggregation breaks them.
     *
     * @return array<string, int>
     */
    public function counts(Builder $filtered, string $column, int $limit): array
    {
        $rows = $filtered
            ->whereNotNull($column)
            ->select($column)
            ->selectRaw('count(*) as hits')
            ->groupBy($column)
            ->orderByDesc('hits')
            ->orderBy($column)
            ->limit($limit)
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->{$column}] = (int) $row->hits;
        }

        return $counts;
    }

    /**
     * Deletes the rows whose `expires_at` has passed, PRUNE_BATCH ids per statement, and returns how many it deleted.
     * Rows without an `expires_at` are kept forever.
     */
    public function prune(): int
    {
        $now   = self::datetime(CarbonImmutable::now('UTC'));
        $total = 0;

        do {
            $ids = $this->query()->where('expires_at', '<', $now)->limit(self::PRUNE_BATCH)->pluck('id')->all();

            if ($ids !== []) {
                $total += $this->query()->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === self::PRUNE_BATCH);

        return $total;
    }

    /**
     * The same values as the plain DISTINCT query, read with a recursive skip scan of the column's index: each step
     * jumps to the next larger value. PostgreSQL before 18 has no skip scan of its own, so its DISTINCT reads every
     * index entry; this reads one per distinct value, and the outer LIMIT stops the recursion early. The equalities
     * narrow every step, so an index that starts with their columns, followed by $column, serves it.
     *
     * @param  array<string, string>  $where
     * @return list<mixed>
     */
    private function skipScan(string $column, int $limit, array $where): array
    {
        $grammar = $this->query()->getGrammar();
        $value   = $grammar->wrap($column);
        $table   = $grammar->wrapTable($this->table);
        $equals  = implode('', array_map(
            static fn (string $name): string => ' and '.$grammar->wrap($name).' = ?',
            array_keys($where),
        ));
        $values = array_values($where);

        $sql = 'with recursive skip_scan(value) as ('
            ."(select {$value} from {$table} where {$value} is not null{$equals} order by {$value} limit 1)"
            .' union all'
            ." select (select {$value} from {$table} where {$value} > skip_scan.value{$equals} order by {$value} limit 1)"
            .' from skip_scan where skip_scan.value is not null'
            .') select value from skip_scan where value is not null limit ?';

        // The equalities are bound once for the first value and once for each step after it.
        return array_column($this->connection->select($sql, [...$values, ...$values, $limit]), 'value');
    }

    /**
     * The hits for a list of ids, in the list's order. A row pruned since its id was read is left out.
     *
     * @param  array<int, mixed>  $ids
     * @return list<array<string, mixed>>
     */
    private function hits(array $ids): array
    {
        $rows = $ids === [] ? [] : $this->query()->whereIn('id', $ids)->get(['id', $this->key, 'document'])->keyBy('id')->all();
        $hits = [];

        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $hits[] = $this->hit($rows[$id]);
            }
        }

        return $hits;
    }

    /**
     * Splits rows into upsert statements of at most WRITE_CHUNK_ROWS rows and WRITE_CHUNK_BYTES of documents. A
     * document larger than the byte limit goes in a statement of its own.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return iterable<list<array<string, mixed>>>
     */
    private function chunks(array $rows): iterable
    {
        $chunk = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $size = strlen((string) $row['document']);

            if ($chunk !== [] && (count($chunk) >= self::WRITE_CHUNK_ROWS || $bytes + $size > self::WRITE_CHUNK_BYTES)) {
                yield $chunk;

                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $row;
            $bytes += $size;
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * A value that is $levels levels deep at most and holds no INF or NAN.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function reduced(array $value, int $levels): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $levels > 1 ? self::reduced($item, $levels - 1) : self::TOO_DEEP;
            } elseif (is_object($item)) {
                $value[$key] = self::plain($item, $levels - 1);
            } elseif (is_float($item) && ! is_finite($item)) {
                // Named here, not by a cast: PHP 8.5 warns when NAN is cast to a string, and Laravel makes that an exception.
                $value[$key] = is_nan($item) ? 'NAN' : ($item > 0 ? 'INF' : '-INF');
            }
        }

        return $value;
    }

    /**
     * An object as json_encode() writes it, or the note when that is more than $levels levels deep. It writes an
     * object by the object's own rules, so nothing can be taken out of one, and INF or NAN inside one is stored as 0.
     */
    private static function plain(object $item, int $levels): mixed
    {
        // PARTIAL_OUTPUT writes the object however deep it goes, and json_decode() takes one level less than its depth.
        $plain = json_decode(json_encode($item, self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR), false, $levels + 1);

        return json_last_error() === JSON_ERROR_NONE ? $plain : self::TOO_DEEP;
    }

    /**
     * @return array<string, mixed>
     */
    private function hit(object $row): array
    {
        /** @var array<string, mixed> $document */
        $document = json_decode((string) $row->document, true, self::DECODE_DEPTH, JSON_THROW_ON_ERROR);

        return $document + ['_id' => $row->{$this->key}];
    }
}
