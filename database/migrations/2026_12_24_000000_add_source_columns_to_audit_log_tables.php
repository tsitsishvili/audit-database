<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds what each audit table lacks and removes what it has. MySQL and MariaDB keep what a failed migration already
 * changed, so a run that stopped part way can be run again.
 *
 * A table that does not exist is skipped when its log uses another driver. When its log uses the database driver, the
 * connection or the table name is wrong, and up() fails instead of being recorded as run.
 */
return new class extends Migration
{
    /**
     * The columns and their widths. COLUMN_WIDTHS in DatabaseHttpLogStore and DatabaseActivityLogStore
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
        $existing = $this->existing();

        foreach ($existing as $name => [$columns, $indexed]) {
            Schema::table($name, function (Blueprint $table) use ($columns, $indexed): void {
                foreach (self::COLUMNS as $column => $width) {
                    if (! in_array($column, $columns, true)) {
                        // Nullable, so code that does not know the columns yet keeps writing.
                        $table->string($column, $width)->nullable();
                    }
                }

                // Paired with occurred_at like the other filters that can match many rows. The indexes also serve the
                // filter dropdowns' DISTINCT.
                foreach (array_diff(array_keys(self::COLUMNS), $indexed) as $column) {
                    $table->index([$column, 'occurred_at']);
                }
            });
        }

        // `migrate --pretend` records nothing, and on an empty database the tables it would create are not there.
        if (! Schema::getConnection()->pretending()) {
            $this->assertNoneMissing($existing);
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
     * @param  array<string, mixed>  $existing  by table name
     */
    private function assertNoneMissing(array $existing): void
    {
        foreach ($this->tables() as $log => $name) {
            if (! array_key_exists($name, $existing) && config("{$log}.driver") === 'database') {
                throw new RuntimeException(sprintf(
                    'The audit table [%s] does not exist on the [%s] connection, but %s.driver is database. '
                    .'Nothing was changed for that table. Check AUDIT_DB_CONNECTION and tables.%s in '
                    .'config/audit_database.php, then run the migration again.',
                    $name,
                    Schema::getConnection()->getName(),
                    $log,
                    $log,
                ));
            }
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
     * @return array<string, string> the table of each log, by the log's config key
     */
    private function tables(): array
    {
        return [
            'http_logs'     => (string) config('audit_database.tables.http_logs', 'audit_http_logs'),
            'activity_logs' => (string) config('audit_database.tables.activity_logs', 'audit_activity_logs'),
        ];
    }
};
