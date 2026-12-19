# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - Unreleased

Requires `tsitsishvili/audit-core` ^1.1.

### Fixed

- Instants at exactly a change of the clocks fell into the wrong time bucket on PHP builds that read the system's
  zoneinfo (Debian and Ubuntu packages). Time zone transitions are now read the same way on every PHP build.

### Changed

- The tests, the CI workflow and the development tooling live in this repository, which is now the source of the
  package instead of a read-only split.
