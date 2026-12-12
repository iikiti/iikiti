# Testing & Performance Budget

## Commands

- **Local full suite (report mode):** `composer test`
  Runs PHPUnit with `XDEBUG_MODE=off` and CLI OPcache enabled. Any test or class hook (`setUpBeforeClass` / `tearDownAfterClass`) taking `>= 1.0s` is reported at the end of the run.
- **Full verification pipeline:** `composer verify`
  Runs PHPStan (`--memory-limit=512M`), Symfony container lint, `composer test:db:check`, and `composer test:ci`.
- **Test DB migration & reset:**
  - `composer test:db:migrate` — runs pending Doctrine migrations against `APP_ENV=test` (`root_test`).
  - `composer test:db:check` — exits non-zero if `root_test` has pending migrations.
  - `composer test:db:reset` — cleanly re-provisions `root_test` from `root` (excluding `audit_log_entries`) and applies all pending migrations (fail-closed on `/_test\d*$/`).

## 1-Second Budget & `#[Group('slow')]` Policy

Every PHPUnit test case and class-level hook is expected to complete in **< 1.0 second** against the local PostgreSQL test database (`root_test`).

- `SlowTestGuardExtension` (registered in `phpunit.xml.dist`) enforces this budget.
- Thresholds can be overridden via `<parameter name="thresholdMs">` or `SLOW_TEST_THRESHOLD_MS`.
- Tests that inherently require multi-process orchestration or external blocking primitives may be exempted with `#[Group('slow')]` and a docblock explaining why.
  - **Current documented exemption:** `AsyncDatabaseConcurrencyIntegrationTest::testSiblingWidgetRendersViaDoctrineWhileAnotherWidgetIsBlockedOnPostgresqlLock` (spawns real multi-worker API subprocesses and coordinates a live PostgreSQL advisory lock over loopback HTTP).

## Full-Text Search Auto-Indexing in Tests

`.env.test` sets `FTS_AUTO_INDEX=false` so non-search integration tests do not pay for synchronous PostgreSQL FTS reindexing on every `EntityManager::flush()`.

Integration tests that verify Doctrine-listener-driven FTS indexing opt in via the `iikiti\CMS\Tests\Support\EnablesSearchAutoIndex` trait, which sets `FTS_AUTO_INDEX=1` in a high-priority `#[Before]` hook before `setUp()` boots the kernel and restores the environment in `#[After]`.

## Test Database Hygiene

`TestDatabaseHygieneExtension` runs once before the `integration` suite and calls `TestPartitionManager::pruneOrphanedTestPartitions()`:

- **Fail-closed guard:** Throws if `APP_ENV !== 'test'` or `current_database()` does not match `/_test\d*$/` (covers `root_test` and ParaTest worker databases `root_test1..N`).
- **Fail-closed migration-drift check:** Checks `doctrine_migrations.dependency_factory` before the integration suite and throws immediately if `root_test` has pending Doctrine migrations, prompting `composer test:db:migrate` (or `composer test:db:reset`).
- **Offline unit runs:** Skips quietly if the database is unreachable so sandboxed unit-only runs continue to work.
- **Positive-marker pruning:** Only deletes stale test rows carrying explicit positive markers (`*.example.test` domains, `it-` prefixed application names, usernames, or token labels) and orphan `objects_site_*` / `content_revisions_site_*` partitions whose site row no longer exists.
