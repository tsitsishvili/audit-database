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
        foreach ($this->tables() as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // COLUMN_WIDTHS in DatabaseHttpLogStore and DatabaseActivityLogStore mirrors these string widths and
                // cuts values to fit them. A width changed here must change there too (their tests check that they
                // match). Nullable, so code that does not know the columns yet keeps writing.
                $table->string('source_app', 64)->nullable()->after('execution_name');
                $table->string('source_runtime', 16)->nullable()->after('source_app');
                $table->string('source_name', 80)->nullable()->after('source_runtime');

                // Paired with occurred_at like the other filters that can match many rows. The indexes also serve the
                // filter dropdowns' DISTINCT.
                $table->index(['source_app', 'occurred_at']);
                $table->index(['source_runtime', 'occurred_at']);
                $table->index(['source_name', 'occurred_at']);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables() as $name) {
            Schema::table($name, function (Blueprint $table): void {
                // The indexes first: SQLite refuses to drop a column an index still names.
                $table->dropIndex(['source_app', 'occurred_at']);
                $table->dropIndex(['source_runtime', 'occurred_at']);
                $table->dropIndex(['source_name', 'occurred_at']);

                $table->dropColumn(['source_app', 'source_runtime', 'source_name']);
            });
        }
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        return [
            (string) config('audit_database.tables.http_logs', 'audit_http_logs'),
            (string) config('audit_database.tables.activity_logs', 'audit_activity_logs'),
        ];
    }
};
