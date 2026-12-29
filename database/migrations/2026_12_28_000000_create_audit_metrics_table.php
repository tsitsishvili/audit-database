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

            // Every list and figure reads one kind, transactions or spans, in a time window.
            $table->index(['kind', 'occurred_at']);
            $table->index(['kind', 'type', 'occurred_at']);
            $table->index(['kind', 'service_name']);
            $table->index(['trace_id', 'occurred_at']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('audit_database.tables.metrics', 'audit_metrics');
    }
};
