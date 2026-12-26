# Elastic Audit for databases

[![Tests](https://github.com/tsitsishvili/audit-database/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/audit-database/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/audit-database)](https://packagist.org/packages/tsitsishvili/audit-database)
[![License](https://img.shields.io/packagist/l/tsitsishvili/audit-database)](LICENSE)
[![PHP](https://img.shields.io/packagist/dependency-v/tsitsishvili/audit-database/php?logo=php&logoColor=white&color=777BB4)](https://packagist.org/packages/tsitsishvili/audit-database)
[![Laravel](https://img.shields.io/packagist/dependency-v/tsitsishvili/audit-core/laravel/framework?label=laravel&logo=laravel&logoColor=white&color=FF2D20)](https://packagist.org/packages/tsitsishvili/audit-core)

[![MySQL](https://img.shields.io/badge/mysql-8%2B-4479A1?logo=mysql&logoColor=white)](#install)
[![MariaDB](https://img.shields.io/badge/mariadb-10.6%2B-003545?logo=mariadb&logoColor=white)](#install)
[![PostgreSQL](https://img.shields.io/badge/postgresql-13%2B-4169E1?logo=postgresql&logoColor=white)](#install)
[![SQLite](https://img.shields.io/badge/sqlite-3.35%2B-003B57?logo=sqlite&logoColor=white)](#install)

`tsitsishvili/audit-database` is the database storage driver for
[Elastic Audit](https://github.com/tsitsishvili/audit-core#readme). It stores HTTP and activity audit logs in MySQL 8+,
MariaDB 10.6+, PostgreSQL 13+ or SQLite 3.35+, with no Elasticsearch needed. It requires
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) `^1.4`, which Composer installs with it.
Performance monitoring (metrics, profiles and the spans on the trace page) needs the
[Elasticsearch driver](https://github.com/tsitsishvili/elastic-audit#readme).

This repository is the source of the package. Issues and pull requests are welcome here; the dashboards and the
installer live in [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme).

## Packages

Elastic Audit is one core and three storage drivers, each in its own repository:

| Package | Role |
|---|---|
| [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) | The core: capture, redaction, queued writes, dashboards, the MCP server, the installer and the health command |
| [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | The Elasticsearch driver, and the metrics and profile store behind performance monitoring |
| [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | The database driver: MySQL, MariaDB, PostgreSQL or SQLite. This repository |
| [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | The file driver: daily JSON Lines files on one server |

## Install

```bash
composer require tsitsishvili/audit-database
php artisan elastic-audit:install
```

The installer asks which subsystems to set up, writes their driver to `.env`, publishes the config and the migrations,
and asks before it runs `php artisan migrate`. It does not set `AUDIT_DB_CONNECTION`, so set that first (see step 1)
when the tables belong on another connection. `--http-driver=database` and `--activity-driver=database` answer without
asking; audit-core's README lists the
[installer's options](https://github.com/tsitsishvili/audit-core/blob/main/README.md#installer). Starting from the core
alone, the installer can also fetch this package. To do it by hand instead:

1. Publish the config, select the driver in `.env`, and point `AUDIT_DB_CONNECTION` at a dedicated connection from
   `config/database.php`, so audit writes never share the application's transactions or load. Left unset, the tables
   go on the default connection. Activity logs are on by default, so set `ACTIVITY_LOGS_DRIVER=database` or
   `ACTIVITY_LOGS_ENABLED=false` even if you only want HTTP logs.

    ```bash
    php artisan vendor:publish --tag=audit-database-config
    ```

    ```dotenv
    HTTP_LOGS_DRIVER=database
    ACTIVITY_LOGS_DRIVER=database
    AUDIT_DB_CONNECTION=audit
    ```

2. Publish the migrations once and run them. The package does not load its migrations by itself, so your application
   decides when the schema changes. Each publish copies them again under a new date, so do not publish them twice.
   `--tag=elastic-audit-database` publishes the config and the migrations together.

    ```bash
    php artisan vendor:publish --tag=audit-database-migrations
    php artisan migrate
    ```

3. Schedule pruning daily. A database has no lifecycle policy, so nothing else deletes expired rows:

    ```php
    Schedule::command('http-logs:prune')->daily();
    Schedule::command('activity-logs:prune')->daily();
    ```

4. Check the connection, tables and columns with `php artisan elastic-audit:health`.

Then use the logging API as with any driver: `HttpLog::make(...)` for outgoing requests and `ActivityLog::record(...)`
or the `ActivityLoggable` trait for activity. See [Documentation](#documentation).

## Configuration

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `AUDIT_DB_CONNECTION` | `audit_database.connection` | none, the default connection |
| none | `audit_database.tables.http_logs` | `audit_http_logs` |
| none | `audit_database.tables.activity_logs` | `audit_activity_logs` |

The migrations read the connection and the table names from `config/audit_database.php` when they run, so set them
before running `php artisan migrate`; the published migrations need no editing. The table names have no env variable.
The driver reads the same names, so changing them after the migrations have run means renaming the tables too.

## Upgrading to 1.3

1.3 stores each record's source (the application, how it was running and the two together) in three new columns,
`source_app`, `source_runtime` and `source_name`, on both tables. The new code needs them, so migrate before you
deploy it:

1. Re-run the installer. It publishes the new migration and keeps one copy of each migration you already have:

    ```bash
    php artisan elastic-audit:install
    ```

2. Add the columns:

    ```bash
    php artisan migrate
    ```

3. Check the tables, still from the new code and before you deploy it. The command fails while a table lacks the
   columns:

    ```bash
    php artisan elastic-audit:health
    ```

4. Deploy. Move the queue workers to the new code with the web processes or before them, never after: a worker on the
   old code cannot read any Elastic Audit job queued by the new code, whether it holds an HTTP log, an activity, metrics
   or a profile. Such a job lands in `failed_jobs`, and `php artisan queue:retry` recovers it once the worker is
   updated. This covers the workers of every queue these settings name: `HTTP_LOGS_QUEUE` (`http_logs.queue`),
   `ACTIVITY_LOGS_QUEUE` (`activity_logs.queue`), `ELASTIC_AUDIT_METRICS_QUEUE` (`elastic_audit_metrics.queue`) and
   `ELASTIC_AUDIT_PROFILES_QUEUE` (`elastic_audit_metrics.profiles.queue`).

Then set `ELASTIC_AUDIT_SOURCE_APP` and, if you published the dashboard views, publish them again: audit-core's
[changelog](https://github.com/tsitsishvili/audit-core/blob/main/CHANGELOG.md) has the whole upgrade order.

Do not publish the migrations again for this, neither with `php artisan vendor:publish --tag=audit-database-migrations`
nor with `--tag=elastic-audit-database`. Both would copy the two create-table migrations under new dates, and `migrate`
would stop on them because the tables exist. Copying the one new
file, `2026_12_24_000000_add_source_columns_to_audit_log_tables.php`, from the package's `database/migrations` by hand
also works; if your create-table migrations carry a later date than it, rename the copy to a date after theirs, so a new
database runs them in order.

The columns are nullable, so the old code keeps writing after the migration. The migration adds three indexes to each
table, which can take time on large log tables, so run it in a quiet period or with your database's online schema change
tooling. It leaves alone the columns and indexes a table already has, so it can be run again after a failure.

A missing table is skipped only when its log uses another driver (`http_logs.driver` or `activity_logs.driver` is not
`database`). When the log uses the database driver, the migration fails and names the table and the connection: check
`AUDIT_DB_CONNECTION` and the table name in `config/audit_database.php`, then run `php artisan migrate` again. If a
table was skipped by mistake, for example because its log's driver was not set yet, roll this migration back or delete
its row from the `migrations` table, then run `php artisan migrate` again.

## Documentation

The guides live in [audit-core](https://github.com/tsitsishvili/audit-core#readme), because every driver shares them:

- [Database Storage](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-storage): this driver
  in depth. The [tables](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#tables),
  [retention and pruning](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-retention-and-pruning),
  the [health checks](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#database-health) and the
  [differences from Elasticsearch](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#differences-from-elasticsearch).
- [Audit Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md): logging outgoing requests and
  incoming callbacks, the
  [configuration reference](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#configuration-reference),
  redaction, queues, the dashboard and
  [troubleshooting](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#troubleshooting).
- [Activity Logs Guide](https://github.com/tsitsishvili/audit-core/blob/main/ACTIVITY_LOGS.md): manual logging, the
  `ActivityLoggable` trait and the activity dashboard.
- [MCP Server Guide](https://github.com/tsitsishvili/audit-core/blob/main/MCP.md): the optional read-only MCP server.
  Its tools read from this driver too.
- [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md): performance monitoring, which needs
  the [Elasticsearch driver](https://github.com/tsitsishvili/elastic-audit#performance-monitoring-storage) as its store.
- [Agent Guide](https://github.com/tsitsishvili/audit-core/blob/main/AGENTS.md): the rules for AI coding agents
  integrating Elastic Audit.

Other storage: [elastic-audit](https://github.com/tsitsishvili/elastic-audit#readme) for Elasticsearch and
[audit-file](https://github.com/tsitsishvili/audit-file#readme) for daily JSON Lines files. Records are never moved
between stores: switching a subsystem to another driver starts it on an empty store.

Project documents:

- [Changelog](CHANGELOG.md)
- audit-core's [Contributing guide](https://github.com/tsitsishvili/audit-core/blob/main/CONTRIBUTING.md) and
  [Coding Standards](https://github.com/tsitsishvili/audit-core/blob/main/CODING_STANDARDS.md), which cover the
  drivers too

## Development

```bash
composer update
composer test           # phpunit, on an in-memory SQLite database
composer analyse        # phpstan
composer format:test    # pint
```

To run the tests against a server, set `AUDIT_TEST_DB` to `mysql`, `mariadb` or `pgsql` and describe the server with
`AUDIT_TEST_DB_HOST`, `AUDIT_TEST_DB_PORT`, `AUDIT_TEST_DB_DATABASE`, `AUDIT_TEST_DB_USERNAME` and
`AUDIT_TEST_DB_PASSWORD`. The tests drop and recreate only the audit tables in that database. To work against a local
checkout of audit-core, see its
[Contributing guide](https://github.com/tsitsishvili/audit-core/blob/main/CONTRIBUTING.md#local-setup).

## License

MIT.
