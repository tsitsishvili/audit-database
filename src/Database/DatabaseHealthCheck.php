<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database;

use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\HealthCheck;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Support\HealthReport;

/**
 * The database part of elastic-audit:health: the connection, and the audit tables and columns of every subsystem
 * stored in the database. Reports nothing when no subsystem uses the database driver.
 *
 * Never throws: the health command does not isolate its tagged checks.
 */
final class DatabaseHealthCheck implements HealthCheck
{
    /** The columns the migrations give audit_http_logs. A test keeps this list equal to the migrations. */
    public const HTTP_LOG_COLUMNS = [
        'id', 'event_id', 'occurred_at', 'provider', 'event_type', 'direction', 'request_id', 'trace_id',
        'service_name', 'execution_type', 'execution_name', 'source_app', 'source_runtime', 'source_name',
        'http_method', 'http_path', 'http_status_code', 'http_status_class', 'http_latency_ms', 'http_timed_out',
        'entity_type', 'entity_id', 'external_id', 'success', 'retention_days', 'expires_at', 'document',
    ];

    /** The columns the migrations give audit_activity_logs. A test keeps this list equal to the migrations. */
    public const ACTIVITY_LOG_COLUMNS = [
        'id', 'event_id', 'occurred_at', 'action', 'actor_type', 'actor_id', 'entity_type', 'entity_id',
        'request_id', 'trace_id', 'service_name', 'execution_type', 'execution_name',
        'source_app', 'source_runtime', 'source_name', 'success', 'retention_days', 'expires_at', 'document',
    ];

    /** The columns the migrations give audit_metrics. A test keeps this list equal to the migrations. */
    public const METRICS_COLUMNS = [
        'id', 'event_id', 'occurred_at', 'kind', 'type', 'name', 'outcome', 'service_name', 'trace_id', 'duration_ms',
        'span_count', 'profile_id', 'self_ms', 'retention_days', 'expires_at', 'document',
    ];

    /** The columns the migrations give audit_profiles. A test keeps this list equal to the migrations. */
    public const PROFILE_COLUMNS = ['id', 'profile_id', 'occurred_at', 'retention_days', 'expires_at', 'document'];

    public function __construct(private readonly AuditStores $stores) {}

    public function run(HealthReport $report, bool $all): void
    {
        $performance = (bool) config('elastic_audit_metrics.enabled', false);
        $profiles    = $performance && (bool) config('elastic_audit_metrics.profiles.enabled', true);

        $subsystems = [
            [AuditStores::HTTP, 'HTTP logs', 'http_logs', 'audit_http_logs', self::HTTP_LOG_COLUMNS, 'http-logs:prune', (bool) config('http_logs.enabled', false)],
            [AuditStores::ACTIVITY, 'Activity logs', 'activity_logs', 'audit_activity_logs', self::ACTIVITY_LOG_COLUMNS, 'activity-logs:prune', (bool) config('activity_logs.enabled', true)],
            [AuditStores::METRICS, 'Metrics', 'metrics', 'audit_metrics', self::METRICS_COLUMNS, 'elastic-audit:metrics:prune', $performance],
            [AuditStores::PROFILES, 'Profiles', 'profiles', 'audit_profiles', self::PROFILE_COLUMNS, 'elastic-audit:profiles:prune', $profiles],
        ];

        $connectionName = $this->connectionName();
        $reachable      = null;

        foreach ($subsystems as [$subsystem, $label, $key, $defaultTable, $columns, $pruneCommand, $enabled]) {
            if ($this->stores->driver($subsystem) !== 'database' || (! $enabled && ! $all)) {
                continue;
            }

            // One connection serves every subsystem, so it is checked and reported once.
            if ($reachable === null) {
                $reachable = $this->checkConnection($report, $connectionName);
            }

            if ($reachable) {
                $table = (string) config("audit_database.tables.{$key}", $defaultTable);

                // An application that updated the package may not have published the newer tables' migrations yet.
                $missingHint = in_array($subsystem, [AuditStores::METRICS, AuditStores::PROFILES], true)
                    ? '; if audit-database was updated since the last install, run php artisan elastic-audit:install first'
                    : '';

                $this->checkTable($report, $connectionName, $label, $table, $columns, $missingHint);
            }

            $report->info("{$label} use the database driver: schedule {$pruneCommand} daily, because a database has no lifecycle policy.");
        }
    }

    private function connectionName(): string
    {
        $name = config('audit_database.connection');

        return is_string($name) && $name !== '' ? $name : (string) config('database.default');
    }

    private function checkConnection(HealthReport $report, string $name): bool
    {
        try {
            app('db')->connection($name)->getPdo();
        } catch (Throwable $e) {
            // The class only: a message can carry the DSN or credentials.
            $report->error("Database connection [{$name}] is not reachable (".class_basename($e).').');

            return false;
        }

        $report->success("Database connection [{$name}] reachable.");

        return true;
    }

    /**
     * @param  list<string>  $expected
     */
    private function checkTable(HealthReport $report, string $connection, string $label, string $table, array $expected, string $missingHint): void
    {
        try {
            $schema = app('db')->connection($connection)->getSchemaBuilder();

            if (! $schema->hasTable($table)) {
                $report->error("{$label} table [{$table}] is missing. Run php artisan migrate{$missingHint}.");

                return;
            }

            $actual  = array_map('strtolower', $schema->getColumnListing($table));
            $missing = array_values(array_filter($expected, static fn (string $column): bool => ! in_array($column, $actual, true)));
        } catch (Throwable $e) {
            $report->error("{$label} table [{$table}] could not be inspected (".class_basename($e).').');

            return;
        }

        if ($missing !== []) {
            $report->error("{$label} table [{$table}] is missing columns: ".implode(', ', $missing).'. Run php artisan migrate; to get a newer audit-database migration, re-run php artisan elastic-audit:install.');

            return;
        }

        $report->success("{$label} table [{$table}] has the expected columns.");
    }
}
