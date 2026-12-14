# AI Usage

This document describes how AI coding assistance was used to build **Enrolment Sync**, what was verified, and real AI mistakes caught and corrected during development.

---

## 1. Where AI Assistance Was Used

- **Workspace & Container Scaffolding:** Drafting `docker/php/Dockerfile`, `docker-compose.yml` extensions for PHP 8.4 + `pdo_pgsql` + Node 22, `composer.json`, and `web/` strict TypeScript + Vite configuration.
- **Database & Domain Logic:** Generating `Config`, `Connection`, `AdvisoryLock`, `Schema`, `TimestampConverter` (with `Pacific/Auckland` DST checks), `EnrolmentRepository`, and the two-pass streaming `ImportEngine` (`buildInFileIndex` bit-packing + chunked evaluation).
- **CLI, HTTP API & React UI:** Writing `SyncCommand`, `PreviewStore`, `Router`, and the React components (`CsvUploadForm`, `SummaryCards`, `PreviewFilters`, `PreviewTable`, `ApplyConfirmationPanel`, `ImportResultPanel`).
- **Test Suites & Documentation:** Drafting PHPUnit unit/integration tests, Vitest component tests, `README.md`, and `DECISIONS.md`.

---

## 2. What Was Reviewed & Independently Verified

- **Docker & Runtime Verification:** Reviewed `docker compose config -q`, container startup (`db` healthy, `api` PHP 8.4.28 with `pdo_pgsql`, `web` Node 22 / Vite 5.4.21), and `GET /api/health`.
- **PostgreSQL 16 Schema Inspection:** Verified the created `enrolments` table, `TIMESTAMPTZ` columns, `uq_enrolments_email_course`, and `CHECK` constraints directly with `psql \d enrolments`.
- **Requirement & Edge-Case Review:**
  - Audited stale vs. equal `source_updated_at` handling and added explicit tests for both cases.
  - Audited the 3-row timestamp scenario (`Row 1: 10:00`, `Row 2: 12:00`, `Row 3: 11:00`) against the brief's wording (*"first occurrence wins"*) and added regression test `testThreeRowTimestampScenarioComparesAgainstWinningFirstOccurrence` (`3bbdfa0`).
  - Verified 200,000-row streaming execution in isolated `php -d memory_limit=128M` subprocesses for both `ImportEngine::preview()` and `bin/sync import --dry-run --format=json`.
  - Verified the full HTTP workflow (`upload -> preview -> filter -> apply -> rejects.csv -> PostgreSQL row count`) against the running Docker stack.

---

## 3. Genuine AI Mistakes Caught & Corrected

### Mistake 1: CLI Dry-Run JSON Header Leaked to `STDOUT` on Error (Commit `0ad17a6`)
- **What Went Wrong:** In Phase 4, the initial implementation of `SyncCommand::runImport` wrote `{"rows":[` to `STDOUT` *before* `ImportEngine::preview()` opened and validated the CSV file. When `CliSyncTest::testCliRejectsInvalidArgumentsAndMissingFileOnStderr` ran against a missing file, `CsvStreamReader::iterate()` threw `CsvException` and `SyncCommand` exited non-zero with an error on `STDERR`, **but `STDOUT` still contained half-written invalid JSON (`{"rows":[`)** instead of remaining empty.
- **How It Was Caught:** `CliSyncTest` failed with `Failed asserting that two strings are identical: Expected '', Actual '{"rows":['`.
- **How It Was Fixed:** Refactored `SyncCommand::runImport` (commit `0ad17a6`) to lazily write `{"rows":[` only when the first `PreviewRow` is yielded (or write `{"rows":[]}` only after `preview()` completes with zero rows), leaving `STDOUT` completely empty on any CSV/file error.

### Mistake 2: Vitest Selector Collision & Host/Container `node_modules` Conflict (Commit `70d9082`)
- **What Went Wrong:** In Phase 5, `App.test.tsx` asserted `screen.getByText("role_conflict_in_file")` after filtering, which threw a multiple-element error because the `<select>` filter `<option>` also rendered `"role_conflict_in_file"`. Separately, sharing host-installed `node_modules` into the Linux `node:22` container caused `ENOENT` / Windows AppLocker blocks on native Rollup binaries.
- **How It Was Caught:** Running `npm test` failed on both the host (AppLocker) and inside the container (selector collision).
- **How It Was Fixed:** Isolated `/app/web/node_modules` as an anonymous Docker volume in `docker-compose.yml` and updated `App.test.tsx` to assert the table email (`user15@example.com`) and `getAllByText("role_conflict_in_file")` (commit `70d9082`).
