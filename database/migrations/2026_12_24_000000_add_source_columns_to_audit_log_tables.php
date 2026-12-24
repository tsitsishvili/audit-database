<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds what each audit table lacks and removes what it has, and skips a table that does not exist. MySQL and MariaDB
 * keep what a failed migration already changed, so a run that stopped part way can be run again.
 */
return new class extends Migration
{
    /**
     * The columns and their widths, in table order. COLUMN_WIDTHS in DatabaseHttpLogStore and DatabaseActivityLogStore
     * mirrors these widths and cuts values to fit them. A width changed here must change there too (their tests check
     * that they match).
     */
    private const COLUMNS = ['source_app' => 64, 'source_runtime' => 16, 'source_name' => 80];

    public function getConnection(): ?string
    {
        return config('audit_database.connection');
    }

    public function up(): void
    {
        foreach ($this->existing() as $name => [$columns, $indexed]) {
            Schema::table($name, function (Blueprint $table) use ($columns, $indexed): void {
                $previous = 'execution_name';

                foreach (self::COLUMNS as $column => $width) {
                    if (! in_array($column, $columns, true)) {
                        // Nullable, so code that does not know the columns yet keeps writing.
                        $table->string($column, $width)->nullable()->after($previous);
                    }

                    $previous = $column;
                }

                // Paired with occurred_at like the other filters that can match many rows. The indexes also serve the
                // filter dropdowns' DISTINCT.
                foreach (array_diff(array_keys(self::COLUMNS), $indexed) as $column) {
                    $table->index([$column, 'occurred_at']);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->existing() as $name => [$columns, $indexed]) {
            Schema::table($name, function (Blueprint $table) use ($columns, $indexed): void {
                // The indexes first: SQLite refuses to drop a column an index still names.
                foreach ($indexed as $column) {
                    $table->dropIndex([$column, 'occurred_at']);
                }

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }

    /**
     * The audit tables that exist, each with the source columns it has and those that are indexed. Read for real under
     * `migrate --pretend` too, which would otherwise find no tables and show no statements.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    private function existing(): array
    {
        return Schema::getConnection()->withoutPretending(function (): array {
            $existing = [];

            foreach ($this->tables() as $name) {
                if (Schema::hasTable($name)) {
                    $columns = array_keys(self::COLUMNS);

                    $existing[$name] = [
                        array_values(array_filter($columns, static fn (string $column): bool => Schema::hasColumn($name, $column))),
                        array_values(array_filter($columns, static fn (string $column): bool => Schema::hasIndex($name, [$column, 'occurred_at']))),
                    ];
                }
            }

            return $existing;
        });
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
