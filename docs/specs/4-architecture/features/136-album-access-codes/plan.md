# Feature Plan 136 – Album Access Codes

_Linked specification:_ [spec.md](spec.md)  
_Linked tasks:_ [tasks.md](tasks.md)  
_Status:_ Draft  
_Last updated:_ 2026-12-22

> Guardrail: Keep this plan traceable back to the governing spec. Reference FR/NFR/Scenario IDs from `spec.md` where relevant, log any new high- or medium-impact questions in the feature's [open-questions.md](open-questions.md), and assume clarifications are resolved only when the spec’s normative sections (requirements/NFR/behaviour/telemetry) and, where applicable, ADRs under `docs/specs/6-decisions/` have been updated.

## Vision & Success Criteria

One album link can be shared with any number of people, each holding their own PIN code, revocable individually and optionally expiring, with per-person tracking. Success means:

- an operator can generate PINs (6 digits by default, `--digits` option, 4-digit batches above 500 refused) through Artisan or `/api/v2/AccessCode::*`, and sees the plaintext PINs exactly once (S-136-17 … S-136-19, S-136-20 … S-136-23, S-136-25);
- a valid PIN unlocks the album; wrong, expired and revoked PINs fail with the same 403; the legacy password is refused once codes exist (S-136-01 … S-136-05, S-136-10, S-136-11);
- revoking or expiring a code stops an already-unlocked session on the very next request, without touching other people's codes or other albums, with no propagation ever (S-136-06 … S-136-09, S-136-14, S-136-30);
- ZIP downloads and full-photo access stay gated by the PIN, and `PasswordDownloadBypassTest` stays green (S-136-13);
- `?password=` never accepts a PIN (S-136-12);
- the quality gate is green (php-cs-fixer, phpstan, scoped PHP tests) and no existing password/unlock test regresses.

## Scope Alignment

- **In scope:** FR-136-01 … FR-136-21 (FR-136-12 semantics blocked on Q-136-04; FR-136-13 threshold blocked on Q-136-03; FR-136-19 blocked on Q-136-05), NFR-136-01 … NFR-136-12, D1 … D18, the Artisan commands CLI-136-01 … 05 and the `/api/v2` routes API-136-01 … 06, plus the unlock-path changes in `App\Actions\Album\Unlock`, `App\Policies\AlbumPolicy` and `App\Http\Middleware\UnlockWithPassword`.
- **Out of scope:** link tokens (`?code=<long token>`, R8, N1), any admin UI panel (R9, N2, UI-136-02 mock-up only), front-end changes (D13), sub-album behaviour beyond the answer to Q-136-01 (N8), per-code permissions, notifications, single-use codes, changes to legacy albums without codes.

## Dependencies & Interfaces

- Upstream unlock path: `App\Actions\Album\Unlock` (`do()`, `propagate()`), `App\Policies\AlbumPolicy` (`UNLOCKED_ALBUMS_SESSION_KEY`, `unlock()`, `isUnlocked()`, `getUnlockedAlbumIDs()`, `isPubliclyOpen()`, `canAccess()`, `canDownload()`, `canAccessFullPhoto()`, `canChangeProtectionPolicy()`), `App\Http\Middleware\UnlockWithPassword`, `App\Http\Controllers\Gallery\AlbumController::unlock`, `UnlockAlbumRequest`, `routes/api_v2.php` (`POST /Album::unlock` with `throttle:10,1`).
- Consumers of `AlbumPolicy::getUnlockedAlbumIDs()` (~30 call sites: `AlbumQueryPolicy`, `ThumbAlbumResource`, `AlbumListController`, `AlbumChildrenController`, `PhotoPolicy`, `PhotoController`, `ZipController` via policies, `FrameController`, `EmbedController`, RSS, smart albums, relations). Revalidating inside `getUnlockedAlbumIDs()` keeps all of them consistent.
- Album model: `App\Models\BaseAlbumImpl` / `App\Models\Album` and `access_permissions` (`public_permissions()`, `password`, `grants_download`, `grants_full_photo_access`); `App\Actions\Album\AlbumsToBeDeletedDTO::executeDelete` (FK checks off on MySQL, Feature 133 D9).
- Hashing & session: `Hash::make` / `Hash::check`, `hash_hmac('sha256', ...)`, `config('app.key')`, `Session`, `RateLimiter`, `Gate`.
- Artisan: `Illuminate\Console\Command`, existing console tests under `tests/Unit/Console/Commands/`.
- REST: `routes/api_v2.php`, request classes in `App\Http\Requests`, resources in `App\Http\Resources`, existing `BaseApiWithDataTest`.
- Tests: `tests/Feature_v2/Album/PasswordDownloadBypassTest.php`, `tests/Unit/Middleware/UnlockWithPasswordTest.php`; fixtures from `BaseApiWithDataTest` (`album4`, `perm4`, users).
- No new library, no new config row (D17), no TypeScript transform (no front-end surface in this increment).

## Assumptions & Risks

- **Assumptions:** SQLite tests enforce foreign keys (`config/database.php` `foreign_key_constraints`), so cascade deletion is testable; MySQL/MariaDB compatibility is checked by review and CI. Shared Feature_v2 fixtures roll back per test and `album_access_codes` starts empty, so existing password tests are unaffected unless they create code rows. `album_id` char(24) + `code_lookup` char(64) fits a MySQL/MariaDB unique index.
- **Risks / Mitigations:**
  - *Per-request bcrypt regression:* a naive implementation would bcrypt-check every row of an album or bcrypt on each request. Mitigation: D2 lookup + D6 revalidation; NFR-136-01/02 asserted with `Hash::spy()` and query counts (T-136-05, T-136-07).
  - *Revocation not immediate:* `getUnlockedAlbumIDs()` is read in ~30 places. Mitigation: revalidate the code map inside `isUnlocked()` and `getUnlockedAlbumIDs()` (D6), never trust the session entry alone; covered by T-136-07/08.
  - *Falling back to the legacy password:* if "has codes" were computed from active codes only, revoking the last code would silently re-enable the old password. Mitigation: D5 counts any row (active, revoked, expired); S-136-10 test.
  - *HMAC key rotation:* `code_lookup` depends on `APP_KEY`; rotating it makes all existing PINs unrecoverable (NFR-136-07, D15). Mitigation: documented as an operator note; bcrypt rows remain.
  - *Shared-NAT lockout and brute force:* Q-136-03 decides N/window; the route `throttle:10,1` stays; the 4-digit guard limits weak batches (NFR-136-05).
  - *CSV injection:* labels are operator-provided and opened in spreadsheets. Mitigation: D11 formula-prefix neutralisation and quoting (T-136-14).
  - *Album delete with FK checks off:* cascade disabled on MySQL/MariaDB (Feature 133 D9). Mitigation: explicit delete in `AlbumsToBeDeletedDTO::executeDelete` (D16, T-136-08).
  - *Migration on dev database:* run `php artisan migrate` only after `php artisan migrate:status` shows no other feature's migration pending; never run `migrate:fresh`/`migrate:reset`/`db:wipe` (AGENTS.md database rules).
  - *Open questions block three increments:* Q-136-03 (I5), Q-136-05 (I8), Q-136-04 (I9). Q-136-01 influences I3 wording only (per-album default). Implementation may proceed on I1 … I4, I6, I7 while they are open; I5, I8, I9 start only once their question is answered and folded into the spec.

## Implementation Drift Gate

Run after all T-136-* are checked: map each FR/NFR/S to classes and tests in a table appended below, rerun the quality gate, record divergences in `open-questions.md`. Commands:

- `vendor/bin/php-cs-fixer fix`
- `make phpstan`
- `php artisan test --filter='AccessCode|PasswordDownloadBypass|UnlockWithPassword|AlbumDeleteTest'`
- existing password/unlock suites covering `App\Actions\Album\Unlock`, `AlbumPolicy` session behaviour and `AlbumController::unlock` (discover the exact filter with `grep -rln "Album::unlock\|UNLOCKED_ALBUMS_SESSION_KEY" tests`)

### Drift gate report

_Not yet run — to be filled after T-136-19 and T-136-20._

## Increment Map

1. **I1 – Schema, model and pure helpers** (FR-136-01, FR-136-02, FR-136-03 format rules, DO-136-01, DO-136-08 helpers, NFR-136-08, S-136-17 … S-136-19)
   - _Goal:_ table/model/factory exist and the deterministic helpers (PIN generator + lookup) are unit-tested.
   - _Preconditions:_ spec agreed; no open question blocks this increment.
   - _Steps:_
     - Tests first: `tests/Unit/AccessCode/PinGeneratorTest.php` (exactly `digits` digits, leading zeros kept, `digits` 4 … 10, 4-digit batch guard: 500 allowed / 501 refused, invalid values) and `AccessCodeLookupTest.php` (HMAC-SHA256 of `album_id:pin` with `APP_KEY`, deterministic, 64 lowercase hex, differs by album, differs from the PIN).
     - Migration `create_album_access_codes_table` (columns, unique `(album_id, code_lookup)`, index `(album_id, id)`, FK `album_id → base_albums.id` cascade). No migration test (owner convention, 2026-11-06): verify with `php artisan migrate:status` and a dev `php artisan migrate` once no other feature's migration is pending, then read the schema back.
     - Model `App\Models\AlbumAccessCode` (UTC times, casts, album relation, `isRevoked()`, `isExpired()`, `isActive()`, `existsForAlbum()`), factory.
     - `App\Actions\AccessCode\PinGenerator`, `AccessCodeLookup`.
   - _Commands:_ `php artisan test --filter='PinGeneratorTest|AccessCodeLookupTest'`, `make phpstan`.
   - _Exit:_ helper tests green, model/migration in place and exercised by I2.

2. **I2 – Generation service and album protection** (FR-136-03, FR-136-04, FR-136-18 creation half, FR-136-21, DO-136-08, NFR-136-03, S-136-15 … S-136-19, S-136-31)
   - _Goal:_ one service creates codes for an album, sets the dummy password on first codes, returns plaintext PINs once and logs TE-136-01 without secrets.
   - _Preconditions:_ I1 done.
   - _Steps:_
     - `tests/Feature_v2/AccessCode/AccessCodeGenerationTest.php` red: first codes on a public album without password set a non-null random password hash; legacy password replaced; non-public / non-regular / smart / root albums refused with nothing changed; validation matrix; labels numbered when `count > 1`; collision retry on the unique index; plaintext only in returned data, no plaintext in DB; TE-136-01 without PIN/lookup/hash; transaction rollback.
     - `App\Services\AccessCode\AccessCodeService::generate()` (one transaction: guard, dummy password via `dummyPassword()`, insert with collision retry, log line).
   - _Commands:_ `php artisan test --filter=AccessCodeGenerationTest`, `make phpstan`.
   - _Exit:_ generation test green; service reused by I6/I7.

3. **I3 – Unlock flow, session map and per-request revalidation** (FR-136-05 … FR-136-08, FR-136-10, FR-136-11 session/delete half, FR-136-15 policy basis, DO-136-09, DO-136-10, NFR-136-01, NFR-136-02, NFR-136-04, NFR-136-06, S-136-01 … S-136-11, S-136-14, S-136-28 … S-136-30)
   - _Goal:_ PIN unlock works with one lookup and one bcrypt; revocation/expiry/deletion are rechecked on every request through `AlbumPolicy`; legacy albums and propagation are untouched.
   - _Preconditions:_ I1, I2 done; Q-136-01 folded into the spec first (default Option A: per-album only).
   - _Steps:_
     - `tests/Feature_v2/AccessCode/AlbumAccessCodeUnlockTest.php` red: valid PIN unlocks; wrong/unknown/malformed/leading-zero mismatch all 403 `Password is invalid`; expired boundary via `travel`; revoked; one revoked code leaves others working; legacy password refused for album with codes (all revoked included); album without codes unchanged; no fan-out with `enable_propagate_unlock_option` on; same PIN digits on two albums independent; legacy `?password` unchanged for albums without codes (URL PIN case in I4); album made private refuses PIN unlock.
     - `Unlock::do()` PIN branch (D5; `allow_access_codes` flag for I4; never `propagate()`); `AlbumPolicy::unlock($album, ?int $code_id = null)` with second session key; `isUnlocked()` validation; `getUnlockedAlbumIDs()` merging valid mapped ids; `AlbumAccessCode::existsForAlbum()`.
     - `tests/Feature_v2/AccessCode/AlbumAccessCodeSessionTest.php` red then green: revoke-after-unlock, expiry-after-unlock (`travel`), `isUnlocked()` false, `getUnlockedAlbumIDs()` excludes stale, mapping mismatch (album A → code of B), per-request no bcrypt (`Hash::spy`), query count with 1 vs 50 codes, album deletion removes rows and kills the session; explicit code deletion in `AlbumsToBeDeletedDTO::executeDelete` (D16).
   - _Commands:_ `php artisan test --filter='AlbumAccessCodeUnlockTest|AlbumAccessCodeSessionTest'`, `php artisan test --filter='PasswordDownloadBypassTest|AlbumDeleteTest'`, `make phpstan`.
   - _Exit:_ unlock and session tests green; existing password/delete suites green.

4. **I4 – Downloads, full-photo access and the URL-parameter middleware** (FR-136-14, FR-136-15, D14, S-136-12, S-136-13)
   - _Goal:_ prove every gate follows the PIN session and make the `?password=` path PIN-blind.
   - _Preconditions:_ I3 done.
   - _Steps:_
     - `tests/Feature_v2/AccessCode/AlbumAccessCodeDownloadTest.php` red: PIN album public + grants_download + grants_full_photo_access → `/api/v2/Zip` and full-photo access refused before unlock, allowed after PIN unlock, refused without grants; `PasswordDownloadBypassTest` kept green.
     - Extend `tests/Unit/Middleware/UnlockWithPasswordTest.php` red: `?password=<valid PIN>` never unlocks; an album with codes cannot be unlocked through `?password=`; albums without codes unchanged; then pass `allow_access_codes: false` from the middleware.
   - _Commands:_ `php artisan test --filter='AlbumAccessCodeDownloadTest|PasswordDownloadBypassTest|UnlockWithPasswordTest'`, `make phpstan`.
   - _Exit:_ download/URL tests green.

5. **I5 – Failed-attempt lockout** (FR-136-13, D9, NFR-136-05, S-136-26) — **BLOCKED: Q-136-03**
   - _Goal:_ per IP + album failed-attempt limiter on top of `throttle:10,1`.
   - _Preconditions:_ Q-136-03 answered and folded into FR-136-13/D9.
   - _Steps:_
     - `tests/Feature_v2/AccessCode/AlbumAccessCodeLockoutTest.php` red: N failures from one IP on one album → 429 before lookup/bcrypt (`Hash::spy`); other IP and other album unaffected; successful unlock clears the counter; route `throttle:10,1` still applies; TE-136-03 trips without the attempted value.
     - Named limiter or `RateLimiter` key `access_code_unlock:<ip>|<album_id>` hit before verification, cleared on success, wired in the unlock path.
   - _Commands:_ `php artisan test --filter=AlbumAccessCodeLockoutTest`, `make phpstan`.
   - _Exit:_ lockout test green; route throttle test still green.

6. **I6 – REST admin surface** (FR-136-09, FR-136-11, FR-136-16, FR-136-18, FR-136-20, DO-136-02 … DO-136-07, DO-136-08 revoke/delete/list, API-136-01 … 04, S-136-20 … S-136-22, S-136-31, TE-136-02)
   - _Goal:_ authorised album owners/admins manage codes over `/api/v2/AccessCode::*` with metadata-only responses.
   - _Preconditions:_ I2 (generation) and I3 (revocation takes effect) done.
   - _Steps:_
     - `tests/Feature_v2/AccessCode/AccessCodeAdminTest.php` red: authorisation matrix on list/create/revoke/delete (admin via `before()`, owner with `may_share`, owner without `may_share` 403, other user 403 even with album access, non-regular album 422); list newest first, 100/page, metadata only, album scope; create returns plaintext once and no secrets afterwards; revoke idempotent, unknown/foreign ids 422, empty/>500 422, other codes untouched; delete removes rows; TE-136-02 without PIN.
     - `CreateAccessCodesRequest`, `ListAccessCodesRequest`, `RevokeAccessCodesRequest`, `DeleteAccessCodesRequest`, `AccessCodeResource`, `AccessCodeCreationResource`, `AccessCodePageResource`, `AccessCodeController`, routes in `routes/api_v2.php`, gate `Gate::check(AlbumPolicy::CAN_CHANGE_PROTECTION_POLICY, [AbstractAlbum::class, $album])`, service methods `list`, `revoke`, `delete` in `AccessCodeService`.
   - _Commands:_ `php artisan test --filter=AccessCodeAdminTest`, `make phpstan`.
   - _Exit:_ admin tests green; plaintext only in the create response.

7. **I7 – Metadata export** (FR-136-18, D11, NFR-136-12, DO-136-08 `exportCsv`, API-136-05, S-136-23, FX-136-01)
   - _Goal:_ metadata-only CSV export over REST and CLI-shareable builder.
   - _Preconditions:_ I6 done.
   - _Steps:_
     - Unit `tests/Unit/AccessCode/AccessCodeCsvTest.php` and feature `tests/Feature_v2/AccessCode/AccessCodeExportTest.php` red: fixed header, one row per code newest first, RFC 4180 quoting, formula `= + - @` prefix neutralised, no `pin`/`code_hash`/`code_lookup` column, attachment headers; `tests/Samples/access-codes-export.csv` fixture (FX-136-01).
     - `AccessCodeService::exportCsv()` + `GET /api/v2/AccessCode::export` (`ExportAccessCodesRequest`).
   - _Commands:_ `php artisan test --filter='AccessCodeCsvTest|AccessCodeExportTest'`, `make phpstan`.
   - _Exit:_ export tests green.

8. **I8 – Artisan commands** (FR-136-17, CLI-136-01 … 04, S-136-25, S-136-31, TE-136-01, TE-136-02)
   - _Goal:_ the four non-import commands behave like their REST counterparts in a scripting-friendly way.
   - _Preconditions:_ I2, I6, I7 done.
   - _Steps:_
     - `tests/Unit/Console/Commands/AccessCodeCommandsTest.php` red: `generate` prints PINs once and exits 0; validation/guard/unknown or non-public album exit non-zero and write nothing; `list` metadata only; `revoke --code` and `--all`; `export` to stdout and `--output`; no command prints a PIN in `list`/`export`.
     - Commands `access-codes:generate`, `access-codes:list`, `access-codes:revoke`, `access-codes:export` delegating to `AccessCodeService` (no logic in the commands).
   - _Commands:_ `php artisan test --filter=AccessCodeCommandsTest`, `make phpstan`.
   - _Exit:_ command tests green.

9. **I9 – Import** (FR-136-19, Q-136-05, API-136-06, CLI-136-05, DO-136-07, S-136-24) — **BLOCKED: Q-136-05**
   - _Goal:_ bulk import per the answered option.
   - _Preconditions:_ Q-136-05 answered and folded into FR-136-19, DO-136-07, API-136-06, CLI-136-05.
   - _Steps:_ tests red (`AccessCodeImportTest` feature + a console case in `AccessCodeCommandsTest`) for the chosen format and guards; implement `AccessCodeService::import()`, `ImportAccessCodesRequest`, `POST /api/v2/AccessCode::import` and `access-codes:import`.
   - _Commands:_ `php artisan test --filter='AccessCodeImportTest|AccessCodeCommandsTest'`, `make phpstan`.
   - _Exit:_ import tests green.

10. **I10 – Tracking fields** (FR-136-12, Q-136-04, S-136-27) — **BLOCKED: Q-136-04**
    - _Goal:_ `use_count`, `first_seen_at`, `last_seen_at` update as decided.
    - _Preconditions:_ Q-136-04 answered and folded into FR-136-12/D12 (and FR-136-07 if Option B changes revalidation).
    - _Steps:_ `tests/Feature_v2/AccessCode/AlbumAccessCodeTrackingTest.php` red for the chosen semantics; implement updates in the unlock path or revalidation per the answer; resource fields already exposed (DO-136-02).
    - _Commands:_ `php artisan test --filter=AlbumAccessCodeTrackingTest`, `make phpstan`.
    - _Exit:_ tracking test green; NFR-136-02 reviewed if Option B/C adds writes to revalidation.

11. **I11 – Documentation and drift gate**
    - _Goal:_ fold every answered question into the spec, keep the map current, run the full gate.
    - _Preconditions:_ all unblocked increments done and I5/I9/I10 resolved and done.
    - _Steps:_ update knowledge map (model, helpers, service, policy session key, `Unlock::do()` branch, REST routes, commands), roadmap row #136, ADR if required by the analysis gate (e.g. `ADR-136-01` for the lookup+bcrypt at-rest scheme and per-request revalidation); strike resolved questions in `open-questions.md`; fill the drift-gate report here; record follow-ups (`?code=` link tokens, admin panel UI-136-02, APP_KEY rotation note).
    - _Commands:_ the full quality gate in **Implementation Drift Gate**.
    - _Exit:_ drift-gate table complete, all tasks `[x]`.

## Scenario Tracking

| Scenario ID | Increment / Task reference | Notes |
|-------------|---------------------------|-------|
| S-136-01 | I3 / T-136-05, T-136-06 | `AlbumAccessCodeUnlockTest` |
| S-136-02 | I3 / T-136-05, T-136-06 | same 403 message asserted for every failure |
| S-136-03 | I1 / T-136-01 (expiry predicate), I3 / T-136-05, T-136-06 | `travel`; equality is expired |
| S-136-04 | I3 / T-136-05, T-136-06 | |
| S-136-05 | I3 / T-136-05, T-136-06; I6 / T-136-12, T-136-13 (revoke service) | |
| S-136-06 | I3 / T-136-07, T-136-08; I6 / T-136-12, T-136-13 | revoke endpoint + next request refused |
| S-136-07 | I3 / T-136-07, T-136-08 | `travel` past `expires_at` |
| S-136-08 | I3 / T-136-05, T-136-06 | `enable_propagate_unlock_option` on |
| S-136-09 | I1 / T-136-01; I3 / T-136-05, T-136-06 | lookup differs by album id |
| S-136-10 | I3 / T-136-05, T-136-06 | any row blocks legacy, revoked included |
| S-136-11 | I3 / T-136-05, T-136-06 | regression cases |
| S-136-12 | I4 / T-136-10 | `UnlockWithPasswordTest` |
| S-136-13 | I4 / T-136-09 | `AlbumAccessCodeDownloadTest` + `PasswordDownloadBypassTest` |
| S-136-14 | I3 / T-136-07, T-136-08 | `Hash::spy()`, query count |
| S-136-15 | I2 / T-136-03, T-136-04 | dummy password |
| S-136-16 | I2 / T-136-03, T-136-04 | refusals |
| S-136-17 | I1 / T-136-01; I2 / T-136-03, T-136-04 | 4-digit guard boundary |
| S-136-18 | I1 / T-136-01; I2 / T-136-03, T-136-04; I6 / T-136-12, T-136-14 | plaintext once |
| S-136-19 | I1 / T-136-01; I2 / T-136-03, T-136-04 | uniqueness, labels |
| S-136-20 | I6 / T-136-12, T-136-13 | authorisation matrix |
| S-136-21 | I6 / T-136-12, T-136-13 | list |
| S-136-22 | I6 / T-136-12, T-136-13 | revoke/delete validation |
| S-136-23 | I6 / T-136-14 | export CSV |
| S-136-24 | I9 / T-136-17 | blocked on Q-136-05 |
| S-136-25 | I8 / T-136-15, T-136-16 | console commands |
| S-136-26 | I5 / T-136-11 | blocked on Q-136-03 |
| S-136-27 | I10 / T-136-18 | blocked on Q-136-04 |
| S-136-28 | I3 / T-136-07, T-136-08 | album delete cleanup |
| S-136-29 | I3 / T-136-05, T-136-06 | album made private |
| S-136-30 | I3 / T-136-07, T-136-08 | mapping mismatch |
| S-136-31 | I2 / T-136-03, T-136-04; I6 / T-136-12, T-136-13; I8 / T-136-15, T-136-16 | one service behind both surfaces |

## Analysis Gate

_Not yet run._ Run [analysis-gate-checklist.md](../../../5-operations/analysis-gate-checklist.md) once the owner has answered Q-136-01, Q-136-03, Q-136-04 and Q-136-05 and their outcomes are folded into `spec.md`; record the reviewer, date and findings here before implementation starts. Specific items to check at that point: whether the lookup+bcrypt scheme and dummy-password gateway warrant `ADR-136-01`; whether Option B or C of Q-136-01 changes `D5`/`D6`; whether Q-136-04 Option B/C changes NFR-136-02 (read-only revalidation).

## Exit Criteria

- [ ] Every FR-136-01 … 21 and NFR-136-01 … 12 is implemented (or explicitly resolved as folded into the spec for Q-136-03/04/05) and mapped in the drift-gate report.
- [ ] New tests were written red first and are green: unit helpers, feature tests for unlock/session/download/admin/export, console command tests; `PasswordDownloadBypassTest` and `UnlockWithPasswordTest` green.
- [ ] `vendor/bin/php-cs-fixer fix` clean, `make phpstan` clean, scoped PHP tests green.
- [ ] No plaintext PIN, `code_hash` or `code_lookup` leaks through any response, export, log or the database (NFR-136-03).
- [ ] Knowledge map, roadmap row #136 and (if required) ADR updated; open questions struck through; follow-ups (`?code=` link tokens, admin panel UI-136-02, APP_KEY rotation) recorded.
- [ ] Drift-gate report appended to this plan.

## Follow-ups / Backlog

- **Link tokens (`?code=<long token>`)** — implemented on 2026-12-22: `album_access_codes.link_token_lookup`, `VerifyLinkToken`, the dedicated `UnlockWithAccessCode` middleware on the album page routes, `--links` on the CLI and `with_links` on the API.
- **Admin UI panel** — implemented on 2026-12-22 for the v7 front end (`resources/js/v7/components/forms/album/AccessCodes.vue`, mounted in the album visibility card, QR through the existing `QrCodeLink`). The v8 tree has no panel yet.
- **Sub-album semantics** — Q-136-01; whichever option is chosen may extend FR-136-07/08 or add an album-tree check.
- **`APP_KEY` rotation** — document that rotating `APP_KEY` invalidates all existing PINs (NFR-136-07, D15); a future improvement could key `code_lookup` with a dedicated config value so sessions/cookies and code lookups rotate independently.
- **Tracking granularity** — Q-136-04; if Option B/C is chosen, revisit NFR-136-02 (revalidation read-only).
- **Import contract** — Q-136-05; if Option B is chosen, add a PIN-policy check (no trivial PINs) and a per-row error report.
- **Optional later:** per-code grants or use cap, QR/CSV delivery helper, expiry reminders, audit of every `getUnlockedAlbumIDs()` consumer for PIN albums (beyond the tests in I4).
