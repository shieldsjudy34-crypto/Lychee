# Feature 136 Tasks – Album Access Codes

_Status: Draft_  
_Last updated: 2026-12-22_

> Keep this checklist aligned with the feature plan increments. Stage tests before implementation, record verification commands beside each task, and prefer bite-sized entries (≤90 minutes).
> **Mark tasks `[x]` immediately** after each one passes verification—do not batch completions. Update the roadmap status when all tasks are done.
> When referencing requirements, keep feature IDs (`F-`), non-goal IDs (`N-`), and scenario IDs (`S-<NNN>-`) inside the same parentheses immediately after the task title (omit categories that do not apply).
> When new high- or medium-impact questions arise during execution, add them to the feature's [open-questions.md](open-questions.md) instead of informal notes, and treat a task as fully resolved only once the governing spec sections (requirements/NFR/behaviour/telemetry) and, when required, ADRs under `docs/specs/6-decisions/` reflect the clarified behaviour.

## Checklist

### I1 – Schema, model and pure helpers

- [ ] T-136-01 – Unit tests red: `PinGeneratorTest` (exact `digits` length, leading zeros kept, `digits` 4 … 10 default 6, 4-digit batch guard 500 allowed / 501 refused, invalid values) and `AccessCodeLookupTest` (HMAC-SHA256 of `album_id:pin` with `APP_KEY`, deterministic, 64 lowercase hex, differs by album, differs from the PIN) (FR-136-02, FR-136-03, NFR-136-05, NFR-136-08, S-136-03 expiry predicate, S-136-17, S-136-18, S-136-19).  
  _Intent:_ Lock the deterministic rules before any table exists.  
  _Verification commands:_  
  - `php artisan test --filter='PinGeneratorTest|AccessCodeLookupTest'` (expected red)  
  _Notes:_ Unit tests extend `AbstractTestCase`; SPDX header on new files.

- [ ] T-136-02 – Migration `create_album_access_codes_table` (columns, unique `(album_id, code_lookup)`, index `(album_id, id)`, FK `album_id → base_albums.id` cascade), model `App\Models\AlbumAccessCode` (UTC times, casts, album relation, `isRevoked()`, `isExpired()`, `isActive()`, `existsForAlbum()`), factory, and the helpers `PinGenerator`, `AccessCodeLookup` (DO-136-01, DO-136-08, FR-136-01, D1, NFR-136-08, NFR-136-11).  
  _Intent:_ Table + model + pure helpers; no controller yet.  
  _Verification commands:_  
  - `php artisan test --filter='PinGeneratorTest|AccessCodeLookupTest'`  
  - `make phpstan`  
  _Notes:_ No migration test (owner convention, 2026-11-06). Check `php artisan migrate:status`; run `php artisan migrate` on the dev DB only when no other feature's migration is pending, then read the schema back. Never run `migrate:fresh`, `migrate:reset` or `db:wipe` (AGENTS.md).

### I2 – Generation service and album protection

- [ ] T-136-03 – `tests/Feature_v2/AccessCode/AccessCodeGenerationTest.php` red: first codes on a public album without password set a random non-null password hash; legacy password replaced and old value no longer unlocks; private / non-public / non-regular (smart, tag, person, root, Unsorted) albums refused with nothing written and permission untouched; validation matrix (digits, count, 4-digit 501 refused / 500 accepted, label > 100, past or unparseable `expires_at`); labels numbered when `count > 1`; collision retried on the unique index; plaintext PIN only in returned data, no plaintext in DB; TE-136-01 logged without PIN/lookup/hash; rollback on failure (FR-136-03, FR-136-04, FR-136-18, FR-136-21, NFR-136-03, S-136-15 … S-136-19, S-136-31).  
  _Intent:_ Red tests for the whole generation contract before writing the service.  
  _Verification commands:_  
  - `php artisan test --filter=AccessCodeGenerationTest` (expected red)

- [ ] T-136-04 – `App\Services\AccessCode\AccessCodeService::generate()` with `dummyPassword()` (one transaction: guard, dummy password on first codes, insert rows with collision retry, TE-136-01) (DO-136-08, D3, D4, FR-136-03, FR-136-04).  
  _Intent:_ Shared generation service for REST (I6) and Artisan (I8).  
  _Verification commands:_  
  - `php artisan test --filter=AccessCodeGenerationTest`  
  - `make phpstan`

### I3 – Unlock flow, session map and per-request revalidation

- [ ] T-136-05 – `tests/Feature_v2/AccessCode/AlbumAccessCodeUnlockTest.php` red: valid PIN unlocks and opens the album; wrong / unknown / malformed / `4271` for `004271` all 403 `Password is invalid`; expired boundary (`travel`: at `expires_at` expired, one second before valid); revoked; one revoked code leaves others working; legacy password refused for an album with codes (all revoked included); album with zero code rows unchanged; no fan-out with `enable_propagate_unlock_option` on; same PIN digits on two albums independent; album made private refuses PIN unlock (FR-136-05, FR-136-06, FR-136-08, FR-136-10, NFR-136-06, S-136-01 … S-136-05, S-136-08 … S-136-11, S-136-29).  
  _Intent:_ Lock the unlock contract and the shared failure path.  
  _Verification commands:_  
  - `php artisan test --filter=AlbumAccessCodeUnlockTest` (expected red)  
  _Notes:_ Precondition: Q-136-01 folded into the spec (default Option A, per-album only).

- [ ] T-136-06 – `Unlock::do()` PIN branch (PIN-only when the album has any code row, never `propagate()`, same `UnauthorizedException('Password is invalid')`, `allow_access_codes` flag default true), `AlbumPolicy::unlock($album, ?int $code_id = null)` with second session key `unlocked_album_access_codes`, `isUnlocked()` validation, `getUnlockedAlbumIDs()` merging valid mapped ids, `AlbumAccessCode::existsForAlbum()` (DO-136-09, DO-136-10, D5, D6, D7).  
  _Intent:_ The core unlock and session behaviour.  
  _Verification commands:_  
  - `php artisan test --filter=AlbumAccessCodeUnlockTest`  
  - `php artisan test --filter='PasswordDownloadBypassTest|GalleryPasswordTest'`  
  - `make phpstan`

- [ ] T-136-07 – `tests/Feature_v2/AccessCode/AlbumAccessCodeSessionTest.php` red: revoke after unlock (`travel`/immediate) denies the next request and `isUnlocked()` is false; expiry after unlock (`travel`) denies the next request; `getUnlockedAlbumIDs()` excludes revoked/expired entries; mapping mismatch (album A → code of album B) not unlocked; no bcrypt on content requests (`Hash::spy`), one PK lookup per PIN-unlocked album and query count constant with 1 vs 50 codes; album deletion removes rows and kills the session (FR-136-07, FR-136-09, FR-136-11, NFR-136-02, NFR-136-04, S-136-06, S-136-07, S-136-14, S-136-28, S-136-30).  
  _Intent:_ Red tests for immediacy, isolation of mappings and performance.  
  _Verification commands:_  
  - `php artisan test --filter=AlbumAccessCodeSessionTest` (expected red)

- [ ] T-136-08 – Revalidation hardening in `AlbumPolicy` (`isUnlocked`, `getUnlockedAlbumIDs` batch `whereIn`, drop stale map entries) and explicit code deletion in `AlbumsToBeDeletedDTO::executeDelete` (D6, D16, NFR-136-02, NFR-136-09).  
  _Intent:_ Make revalidation cheap and keep album deletion cascade-proof on MySQL/MariaDB.  
  _Verification commands:_  
  - `php artisan test --filter='AlbumAccessCodeSessionTest|AlbumAccessCodeUnlockTest'`  
  - `php artisan test --filter='AlbumDeleteTest|PasswordDownloadBypassTest'`  
  - `make phpstan`

### I4 – Downloads, full-photo access and the URL-parameter middleware

- [ ] T-136-09 – `tests/Feature_v2/AccessCode/AlbumAccessCodeDownloadTest.php` red: PIN album (public + dummy password + grants_download + grants_full_photo_access) → `/api/v2/Zip` and full-photo access refused before unlock, allowed after PIN unlock, refused without the grants; `PasswordDownloadBypassTest` kept green (FR-136-15, G5, S-136-13).  
  _Intent:_ Prove the upstream gate invariant holds for PIN albums.  
  _Verification commands:_  
  - `php artisan test --filter='AlbumAccessCodeDownloadTest|PasswordDownloadBypassTest'`

- [ ] T-136-10 – Extend `tests/Unit/Middleware/UnlockWithPasswordTest.php` red: `?password=<valid PIN>` never unlocks; an album with code rows cannot be unlocked through `?password=`; albums without code rows unchanged; then pass `allow_access_codes: false` from `UnlockWithPassword` to `Unlock::do()` (FR-136-14, D14, NFR-136-10, S-136-12).  
  _Intent:_ Keep PINs out of URLs and the legacy middleware path PIN-blind.  
  _Verification commands:_  
  - `php artisan test --filter='UnlockWithPasswordTest|AlbumAccessCodeUnlockTest'`  
  - `make phpstan`

### I5 – Failed-attempt lockout (blocked: Q-136-03)

- [ ] T-136-11 – _Blocked until Q-136-03 is answered and folded into FR-136-13/D9._ `tests/Feature_v2/AccessCode/AlbumAccessCodeLockoutTest.php` red: after the decided N failures from one IP on one album the next attempt is 429 before lookup/bcrypt (`Hash::spy`); other IP and other album unaffected; successful unlock clears the counter; route `throttle:10,1` still applies; TE-136-03 trips without the attempted value; then the limiter keyed `access_code_unlock:<ip>|<album_id>` hit before verification and cleared on success (FR-136-13, D9, NFR-136-05, S-136-26).  
  _Intent:_ Layer per-IP+album lockout on top of the route throttle.  
  _Verification commands:_  
  - `php artisan test --filter=AlbumAccessCodeLockoutTest`  
  - `make phpstan`

### I6 – REST admin surface

- [ ] T-136-12 – `tests/Feature_v2/AccessCode/AccessCodeAdminTest.php` red: authorisation matrix on list/create/revoke/delete (admin allowed, owner with `may_share` allowed, owner without `may_share` 403, other user 403 even with album access, non-regular album 422); list newest first, 100 per page, album-scoped, metadata only; create returns plaintext PINs once, none in later list; revoke idempotent, unknown/foreign ids 422, empty or > 500 ids 422, other codes untouched; delete removes rows; TE-136-02 logged without PIN (FR-136-09, FR-136-11, FR-136-16, FR-136-18, FR-136-20, S-136-20 … S-136-22, S-136-31).  
  _Intent:_ Red tests for every endpoint, authorisation branch and validation case.  
  _Verification commands:_  
  - `php artisan test --filter=AccessCodeAdminTest` (expected red)

- [ ] T-136-13 – Requests `CreateAccessCodesRequest`, `ListAccessCodesRequest`, `RevokeAccessCodesRequest`, `DeleteAccessCodesRequest`; resources `AccessCodeResource`, `AccessCodeCreationResource`, `AccessCodePageResource`; `AccessCodeController`; routes in `routes/api_v2.php` (`GET /AccessCode::list`, `POST /AccessCode::create`, `POST /AccessCode::revoke`, `POST /AccessCode::delete`); gate `Gate::check(AlbumPolicy::CAN_CHANGE_PROTECTION_POLICY, [AbstractAlbum::class, $album])`; service methods `list`, `revoke`, `delete`; TE-136-01/TE-136-02 (API-136-01 … 04, DO-136-02 … 06, D10, D11).  
  _Intent:_ Backend REST surface, no front-end types (no TypeScript transform needed).  
  _Verification commands:_  
  - `php artisan test --filter='AccessCodeAdminTest|AccessCodeGenerationTest'`  
  - `make phpstan`

- [ ] T-136-14 – Unit `tests/Unit/AccessCode/AccessCodeCsvTest.php` and feature `tests/Feature_v2/AccessCode/AccessCodeExportTest.php` red (fixed header `id,album_id,label,expires_at,revoked_at,use_count,first_seen_at,last_seen_at,created_at,updated_at`, one row per code newest first, RFC 4180 quoting, `= + - @` fields prefixed with `'`, no `pin`/`code_hash`/`code_lookup` column, attachment headers, fixture `tests/Samples/access-codes-export.csv`), then `AccessCodeService::exportCsv()`, `ExportAccessCodesRequest` and `GET /api/v2/AccessCode::export` (FR-136-18, API-136-05, D11, NFR-136-12, FX-136-01, S-136-23).  
  _Intent:_ Metadata-only CSV export for both surfaces.  
  _Verification commands:_  
  - `php artisan test --filter='AccessCodeCsvTest|AccessCodeExportTest'`  
  - `make phpstan`

### I7 – Artisan commands

- [ ] T-136-15 – `tests/Unit/Console/Commands/AccessCodeCommandsTest.php` red: `access-codes:generate` prints PINs once (table) and exits 0; validation, 4-digit guard and unknown/non-public/non-regular album exit non-zero and write nothing; `access-codes:list` metadata only (table and `--format=csv`); `access-codes:revoke --code` and `--all`; `access-codes:export` to stdout and `--output`; `list`/`export` never print a PIN (FR-136-17, NFR-136-12, S-136-25, S-136-31).  
  _Intent:_ Red console tests on the shared service.  
  _Verification commands:_  
  - `php artisan test --filter=AccessCodeCommandsTest` (expected red)  
  _Notes:_ Console tests live in `tests/Unit/Console/Commands/` and extend `AbstractTestCase` with `DatabaseTransactions` (see `CreateUserCommandTest`).

- [ ] T-136-16 – Commands `access-codes:generate`, `access-codes:list`, `access-codes:revoke`, `access-codes:export` delegating to `AccessCodeService` (CLI-136-01 … 04, FR-136-17, D10, D11, TE-136-01, TE-136-02).  
  _Intent:_ No logic in commands; identical outcomes to REST.  
  _Verification commands:_  
  - `php artisan test --filter='AccessCodeCommandsTest|AccessCodeAdminTest'`  
  - `make phpstan`

### I8 – Import (blocked: Q-136-05)

- [ ] T-136-17 – _Blocked until Q-136-05 is answered and folded into FR-136-19, DO-136-07, API-136-06, CLI-136-05._ Tests red (`tests/Feature_v2/AccessCode/AccessCodeImportTest.php` plus a console case in `AccessCodeCommandsTest`) for the chosen format, guards and transaction; then `AccessCodeService::import()`, `ImportAccessCodesRequest`, `POST /api/v2/AccessCode::import`, `access-codes:import` (FR-136-19, S-136-24).  
  _Intent:_ Bulk import per the answered option.  
  _Verification commands:_  
  - `php artisan test --filter='AccessCodeImportTest|AccessCodeCommandsTest'`  
  - `make phpstan`

### I9 – Tracking fields (blocked: Q-136-04)

- [ ] T-136-18 – _Blocked until Q-136-04 is answered and folded into FR-136-12/D12 (and FR-136-07/NFR-136-02 if Option B/C)._ `tests/Feature_v2/AccessCode/AlbumAccessCodeTrackingTest.php` red for the chosen semantics (`use_count`, `first_seen_at`, `last_seen_at`, exposed by `AccessCodeResource`), then implement the updates per the answer (FR-136-12, Q-136-04, S-136-27).  
  _Intent:_ Per-person tracking counters.  
  _Verification commands:_  
  - `php artisan test --filter=AlbumAccessCodeTrackingTest`  
  - `make phpstan`

### I10 – Documentation and drift gate

- [ ] T-136-19 – Update knowledge map, roadmap row #136, ADR if the analysis gate requires one (`ADR-136-01`), fold resolved answers into `spec.md` and strike Q-136-01/03/04/05 in `open-questions.md`; link the follow-ups (`?code=` tokens, admin panel UI-136-02, APP_KEY rotation note) (Documentation Deliverables, NFR-136-07).  
  _Intent:_ Keep docs the single source of truth after implementation.

- [ ] T-136-20 – Drift-gate report appended to `plan.md`; full quality gate rerun: `vendor/bin/php-cs-fixer fix`, `make phpstan`, `php artisan test --filter='AccessCode|PasswordDownloadBypass|UnlockWithPassword|AlbumDeleteTest'`, plus the existing password/unlock suites located with `grep -rln "Album::unlock\|UNLOCKED_ALBUMS_SESSION_KEY" tests`.  
  _Intent:_ Prove every FR/NFR/S maps to code and tests, and no password/unlock regression exists.  
  _Verification commands:_  
  - `vendor/bin/php-cs-fixer fix`  
  - `make phpstan`  
  - `php artisan test --filter='AccessCode|PasswordDownloadBypass|UnlockWithPassword|AlbumDeleteTest'`

## Notes / TODOs

- **Blocked tasks:** T-136-11 (Q-136-03), T-136-17 (Q-136-05), T-136-18 (Q-136-04). T-136-05/06 assume the recommended Option A of Q-136-01 (per-album only); revisit if the owner picks B or C. Do not start a blocked task before its question is answered and the spec sections listed in those tasks are updated.
- **Not implemented in this increment:** link tokens (`?code=<long token>`, R8, N1), admin UI panel (R9, mock-up UI-136-02), front-end/Vue changes (D13 — the existing unlock dialog already posts to `Album::unlock`), new translations (none).
- **No migration test:** owner convention (2026-11-06), as in Feature 133; verify via `php artisan migrate:status`, a dev `php artisan migrate` when safe, and reading the schema back. Never run `migrate:fresh`, `migrate:reset` or `db:wipe`.
- **No TypeScript transform:** no resource returned to the front-end changes; do not run `php artisan typescript:transform` unless code creates a resource consumed by the UI.
- **Operator note (NFR-136-07):** rotating `APP_KEY` invalidates all existing PINs (lookup mismatch). Mention it in the knowledge map and release note.
- **Regression watch:** `tests/Feature_v2/Album/PasswordDownloadBypassTest.php` and `tests/Unit/Middleware/UnlockWithPasswordTest.php` must stay green after every increment touching `Unlock`, `AlbumPolicy` or the middleware; also run `AlbumDeleteTest` after T-136-08.
- **FR coverage:** FR-136-01 T-136-01/02; 02 T-136-01/02; 03 T-136-01/03/04; 04 T-136-03/04; 05 T-136-05/06; 06 T-136-05/06; 07 T-136-06/07/08; 08 T-136-05/06; 09 T-136-07/08, T-136-12/13; 10 T-136-05/06; 11 T-136-07/08, T-136-12/13; 12 T-136-18; 13 T-136-11; 14 T-136-10; 15 T-136-09; 16 T-136-12/13; 17 T-136-15/16; 18 T-136-03/04, T-136-12, T-136-14; 19 T-136-17; 20 T-136-12/13; 21 T-136-03/04, T-136-12/13.
