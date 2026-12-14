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
