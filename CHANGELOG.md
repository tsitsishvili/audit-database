# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Two new tables, so re-run the installer and migrate before the new code serves requests: see
[Upgrading to 1.4](README.md#upgrading-to-14).

### Added

- Performance data can be stored in the database: transactions and spans in `audit_metrics`, PHP profiles in
  `audit_profiles`, on the audit connection, with the table names in `audit_database.tables.metrics` and
  `audit_database.tables.profiles`. Two new migrations create them, and `php artisan elastic-audit:install` publishes
  them without copying the migrations an application already has. Schedule `elastic-audit:metrics:prune` and
  `elastic-audit:profiles:prune`.
- `php artisan elastic-audit:health` checks both tables and their columns when performance data goes to the database.

### Changed

- 1.4 requires `tsitsishvili/audit-core` ^1.5.
- Without a driver setting, performance data goes to the first of the activity logs' storage and the HTTP logs' storage
  that can hold it, and the database now can. With the Elasticsearch driver installed and
  `ACTIVITY_LOGS_DRIVER=database`, performance data therefore moves to the database on updating, unless
  `ELASTIC_AUDIT_METRICS_DRIVER` is set or the published `config/elastic_audit_metrics.php` has `elasticsearch` as the
  default of its `driver` key (a copy without that key, or without a default, does not count). With only the HTTP logs
  in the database it moves too when the activity logs are on a driver that cannot hold performance data, such as an
  `audit-file` older than 1.3. To keep it in Elasticsearch, set `ELASTIC_AUDIT_METRICS_DRIVER=elasticsearch` before
  updating either driver.
- An application that already has `ELASTIC_AUDIT_METRICS_ENABLED=true`, but had no store for its performance data and so
  captured nothing, starts capturing to the database as soon as this version is deployed when the database is its
  configured metrics driver or, with none configured, the storage its logs use: migrate first, or prevent it with
  `ELASTIC_AUDIT_METRICS_ENABLED=false` or another driver in `ELASTIC_AUDIT_METRICS_DRIVER`.
- A failed write to an audit table no longer puts the record in the exception message, the log or `failed_jobs`. A write
  of any of the four stores (HTTP logs, activity logs, metrics, profiles) now throws
  `Tsitsishvili\ElasticAudit\Database\Support\WriteFailed`, which names the table and the database's error codes and
  points to `php artisan elastic-audit:health`, instead of `Illuminate\Database\QueryException`. Listeners that inspect
  `AuditOperationFailed::$exceptionClass` see the new class. The framework still recognises a lost connection and a
  deadlock, so queue workers stop and transactions retry as before.

## [1.3.0] - 2026-12-24

Both tables get new columns, so migrate before you deploy, and move the workers of every Elastic Audit queue before the
web processes: see [Upgrading to 1.3](README.md#upgrading-to-13).

### Added

- The source of a record is stored in three nullable, indexed columns on both tables: `source_app`, `source_runtime` and
  `source_name`. A new migration adds them, and `php artisan elastic-audit:install` publishes it without copying the
  migrations an application already has. It leaves alone the columns and indexes a table already has, so it can be run
  again after a failure. A missing table is skipped when its log uses another driver; when its log uses the database
  driver, the migration fails and names the settings to check.
- HTTP and activity logs can be filtered by `source`, `source_app` and `source_runtime`. The filter options list the
  stored values, and the overviews count records per source name, the 20 largest first.

### Changed

- 1.3 requires `tsitsishvili/audit-core` ^1.4.
- `php artisan elastic-audit:health` fails while a table lacks the source columns.

## [1.2.1] - 2026-12-24

No change to the package's PHP code, config or migrations.

### Added

- PHP 8.6 is supported and tested in CI. It needs Laravel 13: on PHP 8.6, Laravel 12 (through 12.78.0) fails as soon
  as a session starts, so CI leaves out the lowest-dependencies run there. The `^8.2` constraint already allowed
  PHP 8.6, and no code needed to change.

### Changed

- The README lists the Elastic Audit packages, links to the guides in audit-core that cover this driver, and says how
  to run the tests.

## [1.2.0] - 2026-12-22

Requires `tsitsishvili/audit-core` ^1.2, whose installer can fetch this driver.

### Fixed

- A record nested deeper than JSON's default depth of 512 levels, which an HTTP body of 511 levels makes, was not
  written and took the records written with it along; one of exactly 512 levels was written and then made every page
  of results it was on fail. Records are now written and read up to 1,000 levels deep, as deep as the Elasticsearch
  driver stores them, so rows of 512 levels that are already stored can be read again. A record JSON still cannot
  hold, because it is deeper than that or holds `INF` or `NAN`, is stored without those parts: what lies past 64
  levels becomes a note and the numbers become their names. Its row keeps every column, so filters, counts and pruning
  still see it.

## [1.1.0] - 2026-12-19

Requires `tsitsishvili/audit-core` ^1.1.

### Fixed

- Instants at exactly a change of the clocks fell into the wrong time bucket on PHP builds that read the system's
  zoneinfo (Debian and Ubuntu packages). Time zone transitions are now read the same way on every PHP build.

### Changed

- The tests, the CI workflow and the development tooling live in this repository, which is now the source of the
  package instead of a read-only split.
