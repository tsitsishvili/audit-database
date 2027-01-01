<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Database\Support\ColumnWidth;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ProfileData;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;

/**
 * Profiles in a database table, one row per profile, found by its profile id. The whole record, call stacks included,
 * is JSON in `document`; the other columns are what pruning reads. Times are stored in UTC to the millisecond.
 */
final class DatabaseProfileStore implements ProfileStore
{
    private readonly DocumentTable $documents;

    public function __construct(ConnectionInterface $connection, string $table)
    {
        // Profiles are never listed, so nothing is sortable.
        $this->documents = new DocumentTable($connection, $table, [], 'profile_id');
    }

    public function write(ProfileData $data): void
    {
        $record        = ProfileRecord::fromData($data);
        $occurredAt    = CarbonImmutable::parse((string) $record['@timestamp'], 'UTC')->utc();
        $retentionDays = ColumnWidth::clamp($record['retention_days'], ColumnWidth::SMALL_INTEGER_MAX);

        $this->documents->upsert([[
            'profile_id'     => $record['profile_id'],
            'occurred_at'    => DocumentTable::datetime($occurredAt),
            'retention_days' => $retentionDays,
            'expires_at'     => DocumentTable::datetime($occurredAt->addDays($retentionDays)),
            'document'       => DocumentTable::document($record),
        ]]);
    }

    public function find(string $profileId): ?array
    {
        return $this->documents->find($profileId);
    }

    public function prune(): int
    {
        return $this->documents->prune();
    }
}
