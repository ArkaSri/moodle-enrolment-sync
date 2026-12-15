# How We Built & Verified This Project

## Partner & Roles
Every app I build is built with approval between me and my partner, AGI Arka from Gemini. He is in charge of writing clean code, I am in charge of guarding the whole flow to match the plan. I decide the spec, architecture, and flow. I review, test, and fix it before it goes to users.

## Step-by-Step Build & Why Each Part Exists
- **Core Logic & Streaming (`src/ImportCore.php` & `BatchImporter.php`)**: Built first so email and name normalisation, email validation, `Pacific/Auckland` to `UTC` timestamp conversion, and row evaluation (`create` vs `skip` reasons such as `invalid_email`, `missing_field`, `bad_date`, and `ends_before_start`) live in one clear place, while `BatchImporter` processes large CSV files in chunks within memory limits.
- **Database & Local Setup (`sql/schema.sql`, `docker-compose.yml`)**: Configured PostgreSQL 16 and local startup so records, statuses, and audit details run cleanly in a local environment without hard-coded connection settings.
- **CLI, HTTP API & Web UI (`bin/sync`, `api/sync.php`, `web/`)**: Added command-line and HTTP entry points alongside the React/TypeScript (Vite) interface so users can upload CSVs, review dry-run previews, run imports, and export `rejects.csv`.
- **Tests & Documentation (`test/`, `README.md`, `DECISIONS.md`)**: Added automated tests, recorded design decisions and ambiguities in `DECISIONS.md`, and documented setup and usage in `README.md`.

## A Mismatch We Caught and Corrected
- When drafting the test suite for `ImportCore`, an early draft assumed a method name that did not match the actual methods implemented in `ImportCore` (`normalizeEmail`, `normalizeName`, `isValidEmail`, `toUtcDateTime`, `evaluateRow`).
- Reviewing the real `ImportCore` implementation against the test checks revealed the mismatch right away, so we aligned the tests with the actual methods and edge cases — such as normalising emails and names, rejecting malformed addresses like `john@example.com@example.com`, converting `Pacific/Auckland` times to `UTC`, and catching invalid date ranges (`ends_before_start`).

## Expected Behaviour & How We Verify Results
- Based on the rules written into the codebase, valid enrolment rows are expected to be accepted (`create`), malformed rows like `john@example.com@example.com` (`invalid_email`) or empty required fields like `user10@example.com` (`missing_field`) are expected to be skipped (`skip`), and case variations such as `user15@example.com` vs `USER15@EXAMPLE.COM` are handled consistently after normalisation.
- Results are verified through unit tests, dry-run/import outputs, PostgreSQL 16 checks (including safe re-runs), and exported `rejects.csv` records before submission. I review before submission and do not submit until I am sure the flow and logic are correct.
