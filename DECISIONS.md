# Architecture & Design Decisions

This document records the engineering decisions, brief ambiguities, and trade-offs made while building **Enrolment Sync**.

---

## 1. Shared Import Core Across CLI and HTTP
- **Decision:** Both the CLI (`SyncCommand`) and HTTP API (`Router` + `PreviewStore`) call the exact same `ImportEngine` and `EnrolmentRepository` in `src/`.
- **Why:** Guarantees identical CSV parsing, normalization, validation, in-file conflict resolution, and database upsert semantics regardless of entry point.
- **Alternative Considered:** Separate validation logic for the HTTP API or duplicating validation in the React frontend. Rejected because drift between CLI and UI classifications would break correctness.

---

## 2. Two-Pass Streaming CSV Processing (`memory_limit=128M`)
- **Decision:** `ImportEngine` uses a two-pass streaming design via `CsvStreamReader` (`fgetcsv(..., escape: '')`) without loading the full file or all `PreviewRow` objects into memory:
  - **Pass 1 (`buildInFileIndex`):** Streams the CSV, validates each row, and for valid rows only packs `(first_line, role_code, role_conflict_flag, source_ts)` into a **single 64-bit PHP integer** keyed by `email\0course_code`.
  - **Pass 2 (`streamClassifiedChunks`):** Streams the CSV in 500-row chunks, looks up only the chunk's winning keys in PostgreSQL (`EnrolmentRepository::fetchByKeys`), and yields `PreviewRow` objects via callback/generator.
- **Trade-off:** Reading the CSV twice sequentially adds minor I/O overhead, but keeps peak PHP memory well under `128M` for 200,000 rows instead of allocating ~200 MB+ of PHP row objects.
- **Alternative Considered:** Loading all rows into PostgreSQL staging tables first. Rejected so `--dry-run` remains 100% read-only with zero database writes.

---

## 3. Validation Order & Classification Precedence
- **Decision:** Validation runs strictly before any in-file or database checks (`RowValidator::validate`):
  1. `missing_field`: Any required column empty after trim, or unrecognized `role`/`status` enum.
  2. `invalid_email`: Fails `FILTER_VALIDATE_EMAIL` after trim + lowercase.
  3. `bad_date`: Fails strict `Pacific/Auckland` ISO-8601 parsing or DST checks.
  4. `ends_before_start`: `ends_at < starts_at`.
- Invalid rows receive `action: skip` and **do not participate** in Pass 1 duplicate, stale, or role-conflict tracking.
- **Ambiguity Resolved — Unrecognized `role`/`status` & Extra CSV Columns:**
  - The brief specifies a fixed 8-value `reason` enum (`ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, `duplicate_in_file`). An empty or unrecognized `role` or `status` maps to `missing_field` rather than inventing an undocumented reason code.
  - Extra columns (such as `notes` in `sample/enrolments_sample.csv`) are tolerated and ignored during validation, while rows shorter than the header are padded with `''` so missing values report `missing_field`.

---

## 4. Duplicate, Stale-Source & Role-Conflict Handling
- **Role Conflicts (`role_conflict_in_file`):** If multiple valid rows in the same file share `(email, course_code)` with different roles (e.g., `user15@example.com` as `assistant` and `USER15@EXAMPLE.COM` as `teacher` in `ENG120`), **every** such row in the file is classified as `action: conflict, reason: role_conflict_in_file` and excluded from database writes.
- **Same-Role Duplicates (`duplicate_in_file` vs. `stale_source`):**
  - The first valid occurrence wins.
  - **Ambiguity Resolved — 3-Row Timestamp Scenario (`Row 1: 10:00`, `Row 2: 12:00`, `Row 3: 11:00`):** Because *"the first occurrence wins"* (Row 1 at `10:00`) and Row 2 (`12:00`) is skipped without taking effect, later rows are compared against the winning first occurrence (`10:00`). Row 3 (`11:00 >= 10:00`) is therefore classified as `duplicate_in_file`, whereas a later row with `09:00 < 10:00` is classified as `stale_source`.
- **Database Comparison & Equal Timestamps:**
  - `incoming.source_updated_at < stored.source_updated_at` → `skip` (`stale_source`), enforced in both PHP and SQL (`WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at`).
  - `incoming.source_updated_at == stored.source_updated_at`: If all normalized fields match, classified as `unchanged` with zero SQL `UPDATE`s (idempotent). If fields differ at the exact same timestamp, the incoming file updates the record.
- **Ambiguity Resolved — Source of Truth vs. Stale Protection:**
  - Because the brief states both *"the database must match the file"* and *"never overwrite stored data with older data"*, imports perform chunked upserts keyed by `(email, course_code)` and do not delete existing database rows that are absent from a partial/export file.

---

## 5. PostgreSQL 16 Schema, Transactions & Advisory Locking
- **Schema:** Single minimal `enrolments` table with `UNIQUE (email, course_code)` (`uq_enrolments_email_course`) and `CHECK` constraints (`role`, `status`, `ends_at >= starts_at`). `UNIQUE (email, course_code)` guarantees at most one enrolment per person/course in PostgreSQL, while valid role changes across separate imports update `role` atomically via `ON CONFLICT (email, course_code) DO UPDATE`.
- **Transactions & Concurrency:** `EnrolmentRepository::applySync()` wraps the entire import in a single transaction (`BEGIN ... COMMIT`, `ROLLBACK` on error) and acquires `pg_advisory_xact_lock` (`AdvisoryLock::acquireTransactionLock`) at transaction start. Transaction-level locking automatically releases on commit, rollback, or connection drop, serializing concurrent CLI/HTTP imports without corrupting data.

---

## 6. Preview Tokens, SHA-256 Verification, Expiry & Atomic Apply
- **Disk-Backed NDJSON Pagination (`PreviewStore`):** Preview rows are streamed to `preview.ndjson` on disk during `POST /api/imports/preview`. Subsequent filter/pagination requests stream `preview.ndjson` and return only the requested slice (`per_page` capped at `200`), never loading 200,000 rows into memory or returning them in one HTTP response.
- **Security & Tamper Protection:**
  - Tokens are 32 lowercase hex characters (`random_bytes(16)`), validated against `/^[a-f0-9]{32}$/` to prevent path traversal.
  - `sha256` of the staged CSV is computed at preview time and re-verified against both the staged file and caller-provided `file_hash` before `apply` (`409 Conflict` on mismatch).
  - Sessions expire after `PREVIEW_TTL_SECONDS` (`3600`s default, returning `410 Gone`) and are pruned by `cleanupExpired()`.
- **Atomic Token Consumption:** `PreviewStore::consumeForApply()` acquires an exclusive file lock (`flock(LOCK_EX)`) on `apply.lock`, re-reads `meta.json`, rejects duplicate applies (`409 already_applied`), runs `ImportEngine::apply()`, and marks `applied: true` before releasing the lock. Two simultaneous `apply` requests cannot both execute.

---

## 7. UTC Storage & Strict `Pacific/Auckland` Timezone Handling
- **Decision:** `TimestampConverter::parseAucklandToUtc()` parses incoming offset-less ISO-8601 timestamps strictly in `Pacific/Auckland` and converts them to UTC (`TIMESTAMPTZ` in PostgreSQL, session timezone `UTC`).
- **DST Edge Cases:**
  - **Nonexistent spring-forward gap times** (e.g., `2026-09-27T02:30:00`) are detected via round-trip wall-clock comparison and rejected as `bad_date`.
  - **Ambiguous fall-back overlap times** (e.g., `2026-04-05T02:30:00`) are detected by checking ±1h UTC offsets for wall-clock collisions and rejected as `bad_date` rather than guessing NZDT vs. NZST.
