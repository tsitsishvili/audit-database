# Elastic Audit for databases

[![Tests](https://github.com/tsitsishvili/audit-database/actions/workflows/tests.yml/badge.svg)](https://github.com/tsitsishvili/audit-database/actions/workflows/tests.yml)
[![Latest version](https://img.shields.io/packagist/v/tsitsishvili/audit-database)](https://packagist.org/packages/tsitsishvili/audit-database)
[![License](https://img.shields.io/packagist/l/tsitsishvili/audit-database)](LICENSE)

`tsitsishvili/audit-database` is the database storage driver for
[Elastic Audit](https://github.com/tsitsishvili/audit-core#readme). It stores HTTP and activity audit logs and
performance data (metrics, profiles and the spans on the trace page) in MySQL 8+, MariaDB 10.6+, PostgreSQL 13+ or
SQLite 3.35+, with no Elasticsearch needed. It requires
[`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) `^1.5`, which Composer installs with it.

On MySQL and MariaDB the `audit_metrics` table needs InnoDB's default `DYNAMIC` row format (or `COMPRESSED`) and a page
size of 16 KB, the default, or more, because one of its indexes is about 1,700 bytes wide. The migrations create this
table whether or not you use performance monitoring.

This repository is the source of the package. Issues and pull requests are welcome here; the dashboards and the
installer live in [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme).

## Packages

Elastic Audit is one core and three storage drivers, each in its own repository:

| Package | Role |
|---|---|
| [`tsitsishvili/audit-core`](https://github.com/tsitsishvili/audit-core#readme) | The core: capture, redaction, queued writes, dashboards, the MCP server, the installer and the health command |
| [`tsitsishvili/elastic-audit`](https://github.com/tsitsishvili/elastic-audit#readme) | The Elasticsearch driver, for logs and performance data |
| [`tsitsishvili/audit-database`](https://github.com/tsitsishvili/audit-database#readme) | The database driver: MySQL, MariaDB, PostgreSQL or SQLite. This repository |
| [`tsitsishvili/audit-file`](https://github.com/tsitsishvili/audit-file#readme) | The file driver: daily JSON Lines files on one server |

## Install

```bash
composer require tsitsishvili/audit-database
php artisan elastic-audit:install
```

The installer asks which features to set up, writes their driver to `.env`, publishes the config and the migrations,
and asks before it runs `php artisan migrate`. It does not set `AUDIT_DB_CONNECTION`, so set that first (see step 1)
when the tables belong on another connection. `--http-driver=database`, `--activity-driver=database` and
`--metrics-driver=database` answer without asking; audit-core's README lists the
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

    For performance monitoring, also set `ELASTIC_AUDIT_METRICS_ENABLED=true`. If your published
    `config/elastic_audit_metrics.php` has `elasticsearch` as the default of its `driver` key, set
    `ELASTIC_AUDIT_METRICS_DRIVER=database` too, or remove the default from that line. See
    [Performance data](#performance-data) for where its data goes.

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
    Schedule::command('elastic-audit:metrics:prune')->daily();    // with performance monitoring
    Schedule::command('elastic-audit:profiles:prune')->daily();   // with PHP profiles
    ```

4. Check the connection, tables and columns with `php artisan elastic-audit:health`.

Then use the logging API as with any driver: `HttpLog::make(...)` for outgoing requests and `ActivityLog::record(...)`
or the `ActivityLoggable` trait for activity. See [Documentation](#documentation).

## Performance data

Transactions and spans go to the `audit_metrics` table and PHP profiles to `audit_profiles`, on the audit connection.
The [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md) covers enabling and capture.

No driver setting is needed when this is the storage the logs use, with one exception: audit-core before 1.5 published
a `config/elastic_audit_metrics.php` that names Elasticsearch as the default, and your copy keeps it:

```php
'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch'),
```

With that line, and without the Elasticsearch driver, nothing is captured. Set `ELASTIC_AUDIT_METRICS_DRIVER=database`,
or remove the default from the line. The variable selects the database whatever the logs use.

The guide gives the [order of the default](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default):
with the Elasticsearch driver also installed, for example, an unset `ACTIVITY_LOGS_DRIVER` keeps performance data in
Elasticsearch.

The database suits production use, within these limits:

- The metrics table grows fast: every query, cache call and outgoing request of a sampled transaction is a row. Control
  it with the sampling rates, the minimum durations and the retention settings.
- A database has no lifecycle policy, so schedule `elastic-audit:metrics:prune` and `elastic-audit:profiles:prune`
  daily. Nothing else deletes expired rows.

Performance figures differ from the Elasticsearch driver's in these ways, on top of the
[differences that apply to logs](https://github.com/tsitsishvili/audit-core/blob/main/AUDIT_LOGS.md#differences-from-elasticsearch)
(the Metrics Guide [compares the storages](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#differences-between-storages)):

- Percentiles over the whole window are exact (nearest rank).
- There is no percentile per chart bucket, so the overview chart has no p95 line and a function's trend shows calls per
  bucket.
- A function trend moves from hours to days on a long window. Past 50,000 trend points in all, or 250,000 rows read for
  them (one per function and quarter hour with calls), the functions page shows its figures without trends.
- Function and transaction names are compared exactly on every database (the `name` column has a binary collation on
  MySQL and MariaDB), while the `name` filter ignores case, on SQLite that of ASCII letters only.

## Configuration

| Env variable | Config key | Default |
|---|---|---|
| `HTTP_LOGS_DRIVER` | `http_logs.driver` | `elasticsearch` |
| `ACTIVITY_LOGS_DRIVER` | `activity_logs.driver` | `elasticsearch` |
| `ELASTIC_AUDIT_METRICS_DRIVER` | `elastic_audit_metrics.driver` | none, [where the logs go](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md#the-default) |
| `AUDIT_DB_CONNECTION` | `audit_database.connection` | none, the default connection |
| none | `audit_database.tables.http_logs` | `audit_http_logs` |
| none | `audit_database.tables.activity_logs` | `audit_activity_logs` |
| none | `audit_database.tables.metrics` | `audit_metrics` |
| none | `audit_database.tables.profiles` | `audit_profiles` |

The migrations read the connection and the table names from `config/audit_database.php` when they run, so set them
before running `php artisan migrate`; the published migrations need no editing. The table names have no env variable.
The driver reads the same names, so changing them after the migrations have run means renaming the tables too.

## Upgrading to 1.4

1.4 requires `tsitsishvili/audit-core` 1.5 and stores performance data in two new tables, `audit_metrics` and
`audit_profiles`. Both are created whether or not you use performance monitoring.

**Migrate before the new code serves requests or runs queue workers.** With `ELASTIC_AUDIT_METRICS_ENABLED=true` and the
database as the storage for performance data, capture starts as soon as the new code runs, also in an application where
monitoring was enabled but off for want of a storage. Until the tables exist, the metric and profile jobs fail and land
in `failed_jobs`; `php artisan queue:retry` recovers them after the migration.

**Performance data in Elasticsearch, logs in the database?** Without a driver setting, what decides is the first of the
activity logs' storage and the HTTP logs' storage that can hold performance data. From this version the database can, so
with `ACTIVITY_LOGS_DRIVER=database` the data moves from Elasticsearch to the database when you update, unless
`ELASTIC_AUDIT_METRICS_DRIVER` is set or your published `config/elastic_audit_metrics.php` has `elasticsearch` as the
default of its `driver` key. To check, open the file and look for this line:

```php
'driver' => env('ELASTIC_AUDIT_METRICS_DRIVER', 'elasticsearch'),
```

A copy without a `driver` key (`elastic-audit` 6 and earlier published it that way), or with no default on that line,
does not keep the data in Elasticsearch.

With only the HTTP logs in the database, the data stays in Elasticsearch while the activity logs are stored there too,
which is their default. It moves if they are on a driver that cannot hold performance data, such as an `audit-file`
older than 1.3. To keep the data in Elasticsearch in every case, set `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before
updating either driver.

1. Re-run the installer. It publishes the two new migrations and keeps one copy of each migration you already have:

    ```bash
    php artisan elastic-audit:install
    ```

2. Create the tables:

    ```bash
    php artisan migrate
    ```

Do not run `vendor:publish` for the migrations again: it would copy the ones you have under new dates, and `migrate`
would stop on them.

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
- [Metrics Guide](https://github.com/tsitsishvili/audit-core/blob/main/METRICS.md): performance monitoring, its capture
  settings and dashboard. This driver can be its store; see [Performance data](#performance-data).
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
