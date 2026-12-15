# Moodle Enrolment Sync

Enrolment Sync tool for importing CSV enrolment data into PostgreSQL 16 via a shared import core across a Web UI, CLI, and HTTP API.

## Overview
Pipeline flow:
`Upload -> Parse -> Validate -> Diff preview -> Apply`

Designed to handle large CSV files (up to 200,000 rows) under `PHP memory_limit=128M` while keeping the database aligned with the file as the source of truth without overwriting newer records (`source_updated_at`).

## Configuration
Database connection settings are configured via environment variables (no hardcoded credentials):
- `DB_HOST` (default: `db` inside Docker Compose)
- `DB_PORT` (default: `5432`)
- `DB_USER` (default: `sync`)
- `DB_PASSWORD` (default: `sync`)
- `DB_NAME` (default: `sync`)

## Setup & Running with Docker Compose
Start PostgreSQL 16, PHP 8.4 CLI/API, and Node 22 Web services:

```bash
docker compose up -d
## Running the CLI
Create the database schema:

`php bin/sync create-schema`

Run a dry-run preview (does not modify the database):

`php bin/sync import --file samples/sample_enrolments.csv --dry-run --format=json`

Run the full import:

`php bin/sync import --file samples/sample_enrolments.csv --format=text`

## Running the Web UI
Start the frontend development server inside `web/` (React + TypeScript with Vite), then open the local app URL in your browser to upload a CSV, inspect the preview and filters, apply the import, view results, and download `rejects.csv`.

## Running Tests
Run the automated test suite in `test/` (adjust the filename if needed to match the test file inside `test/`):

`php test/ImportCoreTest.php`
