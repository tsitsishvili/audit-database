<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('audit_database.connection');
    }

    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            // DatabaseMetricsStore::COLUMN_WIDTHS mirrors these string widths and cuts values to fit them. A width
            // changed here must change there too (DatabaseMetricsStoreTest checks that they match).
            $table->id();
            $table->string('event_id', 36)->unique();
            $table->dateTime('occurred_at', precision: 3);
            $table->string('kind', 16);
            $table->string('type', 64);
            $name = $table->string('name', 255);
            $table->string('outcome', 16)->nullable();
            $table->string('service_name', 128)->nullable();
            $table->string('trace_id', 64)->nullable();
            $table->double('duration_ms');
            $table->unsignedInteger('span_count')->nullable();
            $table->string('profile_id', 64)->nullable();
            $table->double('self_ms')->nullable();
            $table->unsignedSmallInteger('retention_days')->nullable();
            $table->dateTime('expires_at', precision: 3)->nullable();
            // Text, not JSON: MySQL's JSON type re-sorts object keys, and a record must read back exactly as written.
            $table->longText('document');

            // Names are grouped and compared exactly, but the usual collations of these two take names that differ only
            // by case or accents for one. PostgreSQL and SQLite compare exactly already and have no such collation.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $name->charset('utf8mb4')->collation('utf8mb4_bin');
            }

            // Checked with EXPLAIN on MySQL 8.0 and PostgreSQL 16 against the dashboard's queries, over 30 days of 10.3
            // million rows, and on MariaDB 10.6 over 1.9 million. The table took 10 GB on servers sharing 6 GB of memory,
            // where a read that fetches every transaction's row waits for the disk, so the first two indexes hold every
            // column their reads need.
            //
            // All of the overview, and the transaction list with its filters by outcome, duration and name: over 30 days
            // the overview took over a minute with only kind and occurred_at here, and takes under 4 seconds.
            $table->index(
                ['kind', 'occurred_at', 'id', 'duration_ms', 'outcome', 'profile_id', 'type', 'name'],
                $this->indexName('overview'),
            );
            // The functions on the overview and on their own page, and the transaction list's filter by type. In the
            // first index `id` comes right after the time, the order the list is sorted in: further back, MySQL sorted
            // every transaction for each page. This index puts it there for the same reason.
            $table->index(
                ['kind', 'type', 'occurred_at', 'id', 'name', 'duration_ms', 'self_ms'],
                $this->indexName('functions'),
            );
            // The count of the filter by service, and the services in its dropdown.
            $table->index(['kind', 'service_name']);
            // One trace, oldest first, and pruning.
            $table->index(['trace_id', 'occurred_at']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    /**
     * A name for an index whose columns would make Laravel's own longer than the 64 characters MySQL allows. Like
     * Laravel's it starts with the table, because PostgreSQL and SQLite want it unique among all tables.
     */
    private function indexName(string $reads): string
    {
        $table = Schema::getConnection()->getTablePrefix().$this->table();

        return str_replace(['-', '.'], '_', strtolower("{$table}_{$reads}_index"));
    }

    private function table(): string
    {
        return (string) config('audit_database.tables.metrics', 'audit_metrics');
    }
};
