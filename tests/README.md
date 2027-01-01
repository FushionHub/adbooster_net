# Adsbooster Test Suite

PHPUnit 11 test suite for Adsbooster.net (PHP 8.3.38+ / 8.4.29+, vanilla PHP app).

## Layout

```
phpunit.xml                     # suite config + DB env for integration tests
tests/bootstrap.php             # autoload only (DB connects lazily)
tests/make-test-db.php          # one-time: clones dev schema into adsbooster_test
tests/Unit/                     # logic tests (several DO use the test DB — see below)
tests/Integration/              # real DB against the adsbooster_test clone
tests/php_pcov.dll              # (local, gitignored) PCOV coverage driver, Windows only
```

Canonical, current totals live in `docs/ENGINEERING_REPORT.md`
(§ canonical state) — this file intentionally carries no test counts.

## Running

```bash
composer test              # full suite (Unit + Integration)
composer test:unit         # tests/Unit only
composer test:coverage     # full suite + line coverage (needs PCOV/Xdebug)
```

Both suites run against the isolated `adsbooster_test` database (several
"Unit" tests are DB-backed — heartbeat, tracking events, webhook custody —
so a MySQL test DB must be reachable; CI provides a MySQL 8.4 service).
Point PHPUnit at it via `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` /
`DB_PASS` (defaults in `phpunit.xml`: 127.0.0.1:3306, `adsbooster_test`,
root/empty). Example against an isolated instance on 3307:

```bash
DB_PORT=3307 vendor/bin/phpunit
```

On Windows winget PHP builds that don't load `pdo_mysql` by default:
`php -d extension=php_pdo_mysql.dll vendor/bin/phpunit` (Laravel-style
`.dll` flag is Windows-only — never use it on Linux/cPanel).

## Coverage

```bash
# PCOV driver (Windows local installs; gitignored):
php -d extension=php_pdo_mysql.dll -d extension=tests/php_pcov.dll \
    -d pcov.enabled=1 vendor/bin/phpunit --coverage-text
```

## Integration test database

Integration tests never touch the live `adsbooster` database. They run
against `adsbooster_test`, an isolated schema clone, selected via env vars
in `phpunit.xml` (`DB_NAME=adsbooster_test`). The `Database` class honours
`DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` env vars.

Recreate the clone after schema changes:

```bash
php tests/make-test-db.php
```

Every test creates its own sandboxed rows and deletes them in `tearDown()`,
so the test DB stays clean and tests are independent.

## Conventions

- Unit tests target pure logic: TOTP math, gateway registry, validation contract
  (a subset is DB-backed against `adsbooster_test` — see above).
- Integration tests target DB-backed financial logic: escrow payout math,
  wallet crediting, 2FA persistence/recovery.
- `initiatePayment()`'s happy path performs a **live gateway HTTP call** and
  is intentionally NOT covered; mock/refactor before adding it.
- Security-critical and financial code targets 100% coverage.

## Known findings raised by this suite

1. **FIXED** — `EscrowBountyEngine::approveAndReleaseEscrow()` had no guard
   against double release (creator credited twice for one bounty). An
   idempotency guard was added and is pinned by
   `testApproveCannotReleaseEscrowTwice`.
2. **OPEN** — `PaymentProcessor::initiatePayment()` accepts sub-1-cent
   amounts (e.g. `0.0001`). If business rules require a minimum, add a
   floor check.
3. **OPEN** — invoice generation logs `ucfirst(null)` errors during
   `completeTransaction()` for some transaction types (metadata shape).
