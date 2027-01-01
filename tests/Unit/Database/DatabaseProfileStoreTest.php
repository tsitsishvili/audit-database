<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ProfileStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseProfileStore;
use Tsitsishvili\ElasticAudit\Database\DatabaseServiceProvider;
use Tsitsishvili\ElasticAudit\Database\Support\DocumentTable;
use Tsitsishvili\ElasticAudit\Records\ProfileRecord;
use Tsitsishvili\ElasticAudit\Testing\Contracts\ProfileStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs the profile store contract on the database driver: in-memory SQLite by default, or the server that
 * AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class DatabaseProfileStoreTest extends ProfileStoreContractTest
{
    use UsesAuditDatabase;

    public function test_a_profile_at_the_payload_limit_reads_back_whole(): void
    {
        // 2 MB is the default profiles.max_payload_bytes.
        $data = LogDataFactory::profile(['payload' => ['samples' => str_repeat('a', 2 * 1024 * 1024 - 14)]]);
        $this->assertSame(2 * 1024 * 1024, strlen((string) json_encode($data->payload)));

        $this->store()->write($data);

        $this->assertSame(
            ProfileRecord::fromData($data) + ['_id' => $data->profileId],
            $this->store()->find($data->profileId),
        );
    }

    public function test_writing_a_profile_id_twice_leaves_one_row_with_the_last_copy(): void
    {
        $first  = LogDataFactory::profile(['sampleCount' => 1]);
        $second = LogDataFactory::profile(['profileId' => $first->profileId, 'sampleCount' => 9]);

        $this->store()->write($first);
        $this->store()->write($second);

        $this->assertSame(1, DB::connection($this->auditConnection)->table('audit_profiles')->count());
        $this->assertSame(9, $this->store()->find($first->profileId)['sample_count'] ?? null);
    }

    public function test_the_row_carries_the_time_and_expiry_the_prune_reads(): void
    {
        $data = LogDataFactory::profile(['timestamp' => '2026-12-28T10:00:00.123Z', 'retentionDays' => 7]);

        $this->store()->write($data);

        $row = DB::connection($this->auditConnection)->table('audit_profiles')->first();

        $this->assertSame($data->profileId, $row->profile_id);
        $this->assertSame('2026-12-28 10:00:00.123', $row->occurred_at);
        $this->assertSame(7, (int) $row->retention_days);
        $this->assertSame('2027-01-04 10:00:00.123', $row->expires_at);
        $this->assertSame(DocumentTable::document(ProfileRecord::fromData($data)), $row->document);
    }

    public function test_the_store_uses_the_configured_table(): void
    {
        config()->set('audit_database.tables.profiles', 'custom_profiles');
        $this->migrateAuditDatabase(fresh: true);

        $data = LogDataFactory::profile();

        $this->store()->write($data);

        $this->assertSame(1, DB::connection($this->auditConnection)->table('custom_profiles')->where('profile_id', $data->profileId)->count());
        $this->assertSame($data->profileId, $this->store()->find($data->profileId)['_id'] ?? null);
    }

    public function test_a_failed_write_does_not_carry_the_profile_in_its_error(): void
    {
        $data  = LogDataFactory::profile(['transactionName' => 'a-secret-the-error-must-not-hold']);
        $store = $this->store();
        Schema::connection($this->auditConnection)->drop('audit_profiles');

        $this->assertFailedWriteKeepsTheRecordToItself(static fn () => $store->write($data), 'audit_profiles', 'a-secret-the-error-must-not-hold');
    }

    protected static function driverProviders(): array
    {
        return [DatabaseServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.driver', 'database');
    }

    protected function store(): ProfileStore
    {
        $store = $this->app->make(ProfileStore::class);

        $this->assertInstanceOf(DatabaseProfileStore::class, $store);

        return $store;
    }
}
