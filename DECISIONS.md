# Design & Data Decisions

This document records ambiguities identified in the specification and how messy input data is handled consistently across the CLI, HTTP API, and Web UI.

## 1. Email & Name Normalisation
- Email addresses are trimmed and lowercased before validation, matching, and storage so `USER15@EXAMPLE.COM` and `user15@example.com` are treated consistently.
- Malformed email addresses (such as multiple `@` signs in `john@example.com@example.com`) are rejected with `invalid_email`.
- Display names (`first_name`, `last_name`) are trimmed and normalised consistently before saving.

## 2. Missing Fields & Extra CSV Columns (`notes`)
- Required fields that are missing or blank after trimming are rejected with `missing_field` (for example, when `last_name` is empty on a row).
- Extra/informational columns such as `notes` (for example, registrar notes on a row) are preserved or handled safely without breaking schema or import rules.

## 3. Timestamps & Timezones
- Input `starts_at`, `ends_at`, and `source_updated_at` represent local institution time in `Pacific/Auckland` without offset, and are converted to UTC for database storage and comparison.
- Invalid dates or `ends_at` earlier than `starts_at` are flagged during validation (`bad_date`, `ends_before_start`).

## 4. Validation Order & File-Level Checks
- Row-level validation (`invalid_email`, `missing_field`, `bad_date`, `ends_before_start`) runs first, and failing rows do not proceed to later duplicate/conflict checks.
- Within a single file:
  - `duplicate_in_file`: identical `(email, course_code, role)` after the first occurrence is skipped (first occurrence wins).
  - `stale_source`: later row with an older `source_updated_at` than an earlier row is skipped.
  - `role_conflict_in_file`: rows sharing `(email, course_code)` with different `role` values are marked as a conflict.

## 5. Large File Memory Budget & Concurrency
- CSV files up to 200,000 rows are processed in a streaming manner to stay within `PHP memory_limit=128M`.
- Re-importing the same file is idempotent, and concurrent imports are guarded so two runs cannot corrupt data.
