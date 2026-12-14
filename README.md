# Enrolment Sync

An enrolment synchronisation service that ingests Student Information System (SIS) CSV exports into PostgreSQL 16 through a **CLI**, an **HTTP API**, and a **React + TypeScript Web UI**, all sharing one streaming PHP 8.4 import core.

```
Upload / File ─▶ Parse (Stream) ─▶ Validate ─▶ Diff Preview ─▶ Apply (PostgreSQL)
```

---

## Architecture Overview

- **Shared Import Core (`src/Import/` & `src/Database/`):**
  - Two-pass streaming CSV processor (`CsvStreamReader`, `ImportEngine`) designed to handle **200,000+ rows** within PHP's `memory_limit=128M`.
  - Strict validation, normalization (lowercased emails, normalized display names, `Pacific/Auckland` local ISO-8601 timestamps converted to **UTC**), and deterministic classification (`create`, `update`, `unchanged`, `skip`, `conflict`).
  - Transactional PostgreSQL 16 persistence (`EnrolmentRepository`) protected by transaction-scoped advisory locks (`pg_advisory_xact_lock`).
- **CLI (`bin/sync` & `src/Cli/SyncCommand.php`):**
  - `create-schema` initializes the database schema idempotently.
  - `import` supports `--dry-run` and `--format=json|text`.
- **HTTP API (`public/index.php` & `src/Http/`):**
  - Disk-backed preview sessions (`PreviewStore`) with 32-hex-char tokens, SHA-256 file integrity verification, TTL expiry, `flock(LOCK_EX)` atomic apply consumption, server-side filtering/pagination, and `rejects.csv` export.
- **Web UI (`web/`):**
  - React 18 + strict TypeScript + Vite 5 interface supporting CSV upload, full-import summary cards, server-side filters/search/pagination, explicit apply confirmation, and `rejects.csv` download.

---

## Prerequisites & Stack

- **Docker** & **Docker Compose** (v2+)
- Containerized runtimes (no host PHP or PostgreSQL installation required):
  - **PostgreSQL 16** (`postgres:16`)
  - **PHP 8.4** (`php:8.4-cli` with `pdo_pgsql`, `pgsql`, `memory_limit=128M`)
  - **Node 22** (`node:22`, Vite 5.4, TypeScript 5.5, React 18.3)

---

## Quick Start (Docker Compose)

1. **Configure environment variables (optional):**
   Copy `.env.example` to `.env` if you want to override defaults:
   ```bash
   cp .env.example .env
   ```
2. **Build and start all services:**
   ```bash
   docker compose up -d --build
   ```
3. **Verify container health:**
   ```bash
   docker compose ps
   ```
4. **Create the PostgreSQL schema:**
   ```bash
   docker compose exec -T api php bin/sync create-schema
   ```
5. **Open the Web UI:**
   - **Frontend UI:** `http://localhost:5173`
   - **Backend Health Check:** `http://localhost:8080/api/health`

---

## Environment Configuration (`.env.example`)

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_HOST` | `db` | PostgreSQL hostname |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `DB_USER` | `sync` | PostgreSQL user |
| `DB_PASSWORD` | `sync` | PostgreSQL password |
| `APP_ENV` | `local` | Application environment |
| `API_PORT` | `8080` | Host port mapped to PHP API (`8080`) |
| `VITE_API_BASE_URL` | *(empty)* | Optional explicit API origin for production builds |
| `VITE_API_TARGET` | `http://api:8080` | Vite dev server `/api` proxy target |

Optional preview session settings (via environment): `PREVIEW_STORAGE_DIR` (defaults to system temp) and `PREVIEW_TTL_SECONDS` (defaults to `3600`).

---

## CLI Usage

```bash
# Create or verify the PostgreSQL schema (idempotent)
docker compose exec -T api php bin/sync create-schema

# Dry-run preview as strict JSON (does not modify the database)
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Dry-run preview as human-readable text
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=text

# Apply import to PostgreSQL
docker compose exec -T api php bin/sync import --file sample/enrolments_sample.csv --format=json
```

**Dry-run JSON output shape (`--dry-run --format=json`):**
```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```
- `line`: 1-based data row number (header excluded).
- `action`: `create`, `update`, `unchanged`, `skip`, or `conflict`.
- `reason`: `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, or `duplicate_in_file`.
- Diagnostic and error messages are written to `STDERR` with non-zero exit codes.

---

## HTTP API Endpoints

- **`GET /api/health`**
  ```json
  {"status":"ok","service":"enrolment-sync"}
  ```
- **`POST /api/imports/preview?page=1&per_page=50`** (`multipart/form-data` with field `file`, or `text/csv` body)
  - Stages the CSV, computes SHA-256, streams a diff preview, and returns `preview_token`, `file_hash`, `expires_at`, full-import `summary`, `pagination`, and `rows`.
- **`GET /api/imports/{token}/preview?action=&reason=&search=&page=1&per_page=50`**
  - Server-side filtered and paginated preview over the staged session.
- **`POST /api/imports/{token}/apply`** (body: `{"file_hash":"<sha256>"}`)
  - Atomically consumes the preview token, verifies SHA-256 integrity, applies valid `create`/`update` rows in a locked PostgreSQL transaction, and generates `rejects.csv` if any rows were skipped or conflicted.
- **`GET /api/imports/{token}/rejects.csv`**
  - Downloads `rejects.csv` containing `line,action,reason` plus original CSV columns for skipped/conflicted rows.

---

## Running Tests & 200,000-Row Memory Verification

### Backend (PHPUnit)
Install dev dependencies once inside the `api` container, then run the full unit and integration suite:
```bash
docker compose exec -T api composer install
docker compose exec -T api vendor/bin/phpunit --testdox
```
The integration suite includes two dedicated **200,000-row** tests executed under `php -d memory_limit=128M`:
- `ImportEngineIntegrationTest::testStreams200kRowsUnder128MMemoryLimit`
- `CliSyncTest::testCliDryRunStreams200kRowsUnder128MMemoryLimit`

### Frontend (Vitest + TypeScript + Vite Build)
```bash
docker compose exec -T web npm test
docker compose exec -T web npm run build
```

---

## Troubleshooting & Known Limitations

- **Windows Host `npm` / Rollup Native Binary Block:** On Windows environments with Application Control (AppLocker/WDAC) policies, host-side `npm test` / `npm run build` may block `@rollup/rollup-win32-x64-msvc`. `docker-compose.yml` isolates `/app/web/node_modules` inside the Linux `node:22` container; run frontend tests and builds via `docker compose exec -T web ...`.
- **Single-Threaded PHP Built-in Server in Dev:** `api` runs `php -S 0.0.0.0:8080 -t public` for local development. Concurrent apply protection is still enforced at both the filesystem (`flock(LOCK_EX)`) and PostgreSQL (`pg_advisory_xact_lock`) layers, verified via parallel subprocess and multi-connection integration tests.
- **Additive/Upsert Sync Scope:** Valid enrolments are created or updated when `source_updated_at >= stored.source_updated_at`. Existing database rows absent from a subsequent CSV are preserved rather than deleted (see [`DECISIONS.md`](./DECISIONS.md)).
