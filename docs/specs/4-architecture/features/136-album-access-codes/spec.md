# Feature 136 – Album Access Codes

| Field | Value |
|-------|-------|
| Status | Draft |
| Last updated | 2026-12-22 |
| Owners | SILENSER (fork) |
| Linked plan | [plan.md](plan.md) |
| Linked tasks | [tasks.md](tasks.md) |
| Roadmap entry | #136 |

> Guardrail: This specification is the single normative source of truth for the feature. Track high- and medium-impact questions in the feature's [open-questions.md](open-questions.md), encode resolved answers directly in the Requirements/NFR/Behaviour/UI/Telemetry sections below (no per-feature `## Clarifications` sections), and use ADRs under `docs/specs/6-decisions/` for architecturally significant clarifications (referencing their IDs from the relevant spec sections).

## Overview

This fork adds a layer on top of Lychee's album passwords so that one album link can be shared with any number of people, each with their own unique PIN code, individually revocable, optionally expiring, with per-person tracking. Codes live in a new `album_access_codes` table (lookup key + bcrypt hash, never plaintext); the upstream unlock path (`App\Actions\Album\Unlock`, `App\Policies\AlbumPolicy`) gains a PIN branch and per-request revalidation of the session-held code. An album that has codes keeps Lychee's public gateway (a public permission carrying a random unusable password) and refuses its legacy shared password. The admin surface is backend-only in this increment: five Artisan commands and six REST endpoints under `/api/v2/AccessCode::*`. No front-end files change; the existing v7/v8 unlock dialog posts to `Album::unlock` unchanged.

Decisions already settled by the owner (2026-12-22) are recorded as R1 … R12 and D1 … D18. Open questions: Q-136-01 (codes and sub-albums), Q-136-03 (lockout threshold), Q-136-04 (tracking semantics), Q-136-05 (import semantics). Q-136-02 (mixing legacy password and PINs) is settled and resolved. History is in [open-questions.md](open-questions.md).

## Owner requirements (settled 2026-12-22)

- R1: one album link can be shared with any number of people, each with their own unique PIN code, individually revocable and optionally expiring, with per-person tracking.
- R2: PINs are 6 digits by default; the generator takes a `--digits` option and refuses 4 digits when more than 500 codes are requested for one album.
- R3: codes are reusable; single-use would break "who viewed / how often".
- R4: `expires_at` is nullable; no expiry by default.
- R5: a PIN is never stored in plaintext. The plaintext PIN is revealed exactly once, at creation (CLI output, API response, CSV). Later exports contain metadata only.
- R6: revocation and expiry take effect on EVERY request, not only at unlock time.
- R7: a PIN never unlocks any other album (no propagation), even with `enable_propagate_unlock_option` enabled.
- R8: a per-person link (`?code=<long token>`) opens the album without typing a PIN. The token is long and random, handed out once, and only its keyed lookup is stored. The legacy `?password=` path never accepts a PIN.
- R9: the admin surface is Artisan + REST, plus an "Access PINs" panel in the v7 album visibility card (create, list, revoke, delete, export, import, one-time PIN and link reveal with QR).
- R10: an album with codes must be public and carry a password on its public permission (any value), because Lychee's `isPubliclyOpen()` and the front-end unlock dialog key off that password. The generator sets a random unusable dummy password when an album gets its first codes.
- R11: if an album has any access codes, the legacy shared password is NOT accepted for it.
- R12: failed unlock attempts are locked out per IP + album on top of the existing route throttle (`throttle:10,1`).

## Goals

- G1: an operator can generate N unique PINs for a regular public album (default 6 digits), see the plaintext PINs once, and hand one PIN to each recipient.
- G2: a recipient unlocks the album with their own PIN; wrong, expired or revoked PINs fail with the same response; the album's legacy password no longer works once codes exist.
- G3: revoking or expiring one person's code stops that person on their next request without touching anyone else's codes, and never affects another album (no propagation).
- G4: operators can list, revoke, delete, export (metadata only) and import codes through Artisan and `/api/v2`; the plaintext PIN never appears again after creation.
- G5: the existing password, download and full-photo gates remain enforced for a PIN-protected album.

## Non-Goals

- N1: an access-code panel in the v8 front end — the v7 panel is the shipped admin UI (R9); v8 is opt-in (`V8_ENABLED`) and has none yet.
- N3: any change to the legacy album password mechanism for albums without codes (password strength, hashing, UI).
- N4: codes on smart, tag, person, root or Unsorted albums (no public permission exists there) — FR-136-21.
- N5: per-code permissions (download, upload, full photo access are still the public permission's grants; the PIN only gates access).
- N6: galleries or users: codes do not authenticate accounts and grant nothing to logged-in roles beyond what the album's public permission already grants (owners and admins keep their existing access).
- N7: single-use codes, PIN rotation schedules, notification of expiry, or e-mailed PINs (delivery is the operator's job; plaintext is shown once).
- N8: sub-album inheritance — Q-136-01 (open).

## Design decisions (lightweight, noted here per AGENTS.md)

- D1: **storage.** New table `album_access_codes` (DO-136-01): `id` bigint PK, `album_id` char(24) FK to `base_albums.id` with cascade delete, `code_lookup` char(64), `code_hash` string, `label`, `expires_at`, `revoked_at`, `use_count`, `first_seen_at`, `last_seen_at`, `created_at`, `updated_at`. Model `App\Models\AlbumAccessCode`; times stored in UTC. Only regular albums (`Album`) take codes, because only they have a public permission (mirrors Feature 133 FR-133-04).
- D2: **lookup and hash.** `code_lookup = HMAC-SHA256(APP_KEY, album_id . ':' . pin)` as 64 lowercase hex characters; `code_hash = Hash::make(pin)` (Laravel's configured bcrypt). `code_lookup` exists because bcrypt hashes are salted and cannot be searched: without it an unlock attempt would run one bcrypt check per row of the album. Unlock computes the lookup, reads the single matching row through the unique index `(album_id, code_lookup)`, then runs `Hash::check(pin, code_hash)` on that one row.
- D3: **PIN format and generation.** A PIN is a string of exactly `digits` decimal digits; leading zeros are kept (`004271` is a valid 6-digit PIN, `4271` is not). `digits` is an integer 4 … 10, default 6. A single create/generate batch takes `count` 1 … 1000 (default 1). When `digits = 4` and `count > 500`, the batch is refused (CLI non-zero exit, REST 422) and nothing is created; `count = 500` with 4 digits is allowed. PINs are unique within an album (unique index; a collision is retried); the same digits on another album are a different PIN (different lookup, different row). `label` is nullable, max 100 characters; when `count > 1` and a label is given, codes are labelled `<label> 1` … `<label> N`. `expires_at` is nullable, ISO-8601, must be in the future at creation, stored in UTC. Codes are reusable; there is no single-use flag.
- D4: **album protection.** Codes can only be created on a regular album that already has a public permission row (`access_permissions` with `user_id` and `user_group_id` null). If the album has a public permission with no password, or with a legacy password, the first create sets `password = Hash::make(<random 64-character hex string>)`; that random value is discarded and never shown, so it is an unusable dummy password that no one can enter. On later creates the stored password is left untouched. If the album is made private (public permission removed) after codes exist, normal access rules apply and `Album::unlock` refuses as for any album without a public permission; the codes are kept and become effective again if the album is made public with a password again.
- D5: **unlock flow** (`App\Actions\Album\Unlock::do()`). If the album has at least one `album_access_codes` row (active, revoked or expired — any status), the album is PIN-only: the legacy `Hash::check($password, $album_password)` is NOT run. The action computes `code_lookup`, reads the one matching row for this `album_id`; if none, or if `Hash::check` fails, or if the row is revoked (`revoked_at !== null`) or expired (`expires_at !== null && expires_at <= now`), it throws the existing `UnauthorizedException('Password is invalid')` (identical status and message, no oracle). An active code unlocks the album with that code id and **never** calls `propagate()`. If the album has zero code rows, the legacy path runs exactly as before, propagation included.
- D6: **session and per-request revalidation.** `AlbumPolicy::unlock(BaseAlbum|BaseAlbumImpl $album, ?int $access_code_id = null)`: `null` pushes into the existing `UNLOCKED_ALBUMS_SESSION_KEY`; a code id is stored in a second session key, `UNLOCKED_ALBUM_ACCESS_CODES_SESSION_KEY = 'unlocked_album_access_codes'`, as a map `album_id => code_id`. `isUnlocked($album)`: a hit in the legacy list is true (old session-only behaviour); otherwise the map entry is revalidated — load the row by primary key, require `album_id === $album->id`, `revoked_at === null`, `expires_at === null || expires_at > now`; otherwise false. `getUnlockedAlbumIDs()` (used by the query policies, thumbnails, listings, downloads and ~30 call sites) returns the legacy ids merged with the album ids whose mapped code still validates, loading mapped rows in one `whereIn` query. Revoked, expired, deleted or mismatched entries are therefore dropped on every request. No bcrypt runs on revalidation.
- D7: **no propagation, isolation.** The PIN path never calls `propagate()`, whatever `enable_propagate_unlock_option` says. Lookups always include `album_id`; a code row belongs to one album only.
- D8: **revocation, expiry, deletion.** Revoke sets `revoked_at = now` (idempotent: an already revoked row keeps its timestamp); the row stays for tracking. Expiry is computed from `expires_at` (`now >= expires_at` is expired). Delete removes the row. All three take effect on the very next request of an already unlocked session through D6. One code's revoke or delete never touches another code.
- D9: **failed-attempt lockout.** On the PIN unlock path a named limiter keyed `access_code_unlock:<ip>|<album_id>` counts failed attempts; once tripped, further attempts are refused (429) before any lookup or bcrypt; a successful unlock clears the counter. Failures on other albums or from other IPs are unaffected. The existing route `throttle:10,1` stays in place. Threshold and window: **Q-136-03 (open; proposed 5 failures / 15 minutes)**.
- D10: **admin surface and authorisation.** REST under `/api/v2`: `GET /AccessCode::list`, `POST /AccessCode::create`, `POST /AccessCode::revoke`, `POST /AccessCode::delete`, `GET /AccessCode::export`, `POST /AccessCode::import` (API-136-01 … 06). Each request resolves the album from `album_id` and checks `Gate::check(AlbumPolicy::CAN_CHANGE_PROTECTION_POLICY, [AbstractAlbum::class, $album])`: 403 when false (admins pass through `BasePolicy::before`; an owner needs `may_share`, `canChangeProtectionPolicy`); only regular albums are accepted (422 otherwise). Artisan commands are the server-operator surface; shell access is the authorisation. Both surfaces call the same service.
- D11: **metadata and CSV.** Resources, list, export and logs carry metadata only (`id`, `album_id`, `label`, `status`, `expires_at`, `revoked_at`, `use_count`, `first_seen_at`, `last_seen_at`, `created_at`, `updated_at`); `pin`, `code_hash` and `code_lookup` are never serialised. Plaintext `pin` appears only in the creation output (API create response, CLI generate output; and import output if Q-136-05 chooses generation). Export CSV is UTF-8, RFC 4180 quoted, fixed header `id,album_id,label,expires_at,revoked_at,use_count,first_seen_at,last_seen_at,created_at,updated_at`, one row per code newest first; a field whose first character is `=`, `+`, `-` or `@` is prefixed with `'` (spreadsheet formula neutralisation). REST export is an attachment (`Content-Disposition: attachment; filename="album-<album_id>-access-codes.csv"`).
- D12: **tracking.** `use_count` defaults to 0; `first_seen_at` and `last_seen_at` are nullable. What updates them is **Q-136-04 (open)**; until resolved the fields exist in the schema and are returned as metadata.
- D13: **no front-end change.** The existing v7/v8 album unlock dialog posts the entered value to `POST /api/v2/Album::unlock` and needs no change; PINs are entered there. UI-136-01 records the dialog, UI-136-02 is the mock-up of the future admin panel (not built, R9).
- D14: **URL parameter path.** `App\Http\Middleware\UnlockWithPassword` (`?password=`, behind `unlock_password_photos_with_url_param`) must never accept a PIN: it keeps the legacy path only, and an album that has any code rows cannot be unlocked through the URL parameter at all. PIN strings are not accepted in URLs (they would leak in referrers, proxies and logs). Implemented by calling the unlock logic in legacy-only mode.
- D15: **APP_KEY.** `code_lookup` is keyed with `APP_KEY`. Rotating `APP_KEY` changes every future lookup, so existing PINs stop matching (they cannot be recomputed without the plaintext); admins must regenerate. Documented as an operational consequence.
- D16: **album deletion.** Deleting an album deletes its code rows (FK cascade). Because `AlbumsToBeDeletedDTO::executeDelete` runs with foreign key checks off, which on MySQL/MariaDB also disables the cascade (Feature 133 D9), that path deletes the album's access codes explicitly.
- D17: **no new settings.** The feature is per album and always available in this increment; no config row, no instance toggle, no `support:*` edition middleware.
- D18: **follow-up.** Link tokens (`?code=<long token>`, R8) are recorded in the plan's Follow-ups/Backlog and are not part of this spec's requirements.

## Functional Requirements

| ID | Requirement | Success path | Validation path | Failure path | Telemetry & traces | Source |
|----|-------------|--------------|-----------------|--------------|--------------------|--------|
| FR-136-01 | Storage. Table `album_access_codes` with the columns, indexes (`unique (album_id, code_lookup)`, `index (album_id, id)`) and FK cascade of DO-136-01; model `App\Models\AlbumAccessCode` with UTC times, relation to the album, and status helpers (`isRevoked()`, `isExpired()`, `isActive()`). | Migration creates the table on SQLite, MySQL and MariaDB (char(24) + char(64) unique key fits). | — | FK rejects an unknown `album_id`; duplicate `(album_id, code_lookup)` rejected by the unique index. | — | D1, NFR-136-09. |
| FR-136-02 | Lookup key and hash. `code_lookup = HMAC-SHA256(APP_KEY, album_id . ':' . pin)` (64 lowercase hex); `code_hash = Hash::make(pin)`. The plaintext PIN is never stored, logged or serialised after creation. Unlock reads the single row through `(album_id, code_lookup)` and verifies `Hash::check($pin, $row->code_hash)` on it. | Unlock with a valid PIN finds one row and bcrypt verifies it. | The submitted value is used verbatim as a string; no trimming or normalisation. | No row, bcrypt mismatch, revoked or expired all yield the same 403 `Password is invalid`. | TE-136-01/02/04 never include the PIN, lookup or hash. | R5, D2, NFR-136-01, NFR-136-03. |
| FR-136-03 | Generation rules. `digits` integer 4 … 10 (default 6), `count` integer 1 … 1000 (default 1), `label` nullable string ≤ 100, `expires_at` nullable date after now (UTC). `digits = 4` with `count > 500` refused (422 / CLI non-zero), `count = 500` accepted. PINs are numeric strings of exactly `digits` characters with leading zeros preserved, unique within the album (collision retried), reusable (no single-use). With `count > 1` and a label, labels become `<label> 1` … `<label> N`. All rows of a batch are created in one transaction. | N rows created, plaintext PINs returned once, labels and expiry stored. | 422 / non-zero exit for digits outside 4 … 10, count outside 1 … 1000, digits 4 with count > 500, label > 100 chars, unparseable or past `expires_at`; nothing created. | PIN space exhausted or persistent collision: error, transaction rolled back, nothing created. | TE-136-01. | R2, R3, R4, D3, S-136-17, S-136-19. |
| FR-136-04 | Album protection on first codes. Creation requires a regular album (`Album`) with an existing public permission row. When the album gets its first code row, its public permission password is set to `Hash::make(<random 64-char hex, discarded>)` (replacing any legacy password); later creates leave it. | Album becomes public with a non-null password hash nobody can match; `isPubliclyOpen()` is false until the PIN session validates; the front-end unlock dialog shows. | Non-regular album (smart, tag, person, root, Unsorted) or album without a public permission → 422 (CLI non-zero), nothing created, permission untouched. | Transaction rollback on failure leaves password and rows unchanged. | TE-136-01. | R10, D4, D10, S-136-15, S-136-16. |
| FR-136-05 | Unlock with a PIN (`POST /api/v2/Album::unlock`, existing route and request). The request's `password` value is routed by `Unlock::do()` (D5): when the album has code rows, lookup → bcrypt → status checks; success unlocks that album for the session with the code id (`AlbumPolicy::unlock($album, $code_id)`), records tracking per FR-136-12, answers as today (204). | Valid active unexpired PIN: album unlocked for the session; `Album::head`, `Album::photos`, downloads follow the public grants. | PIN used verbatim; a wrong length or non-digit string simply fails. | Wrong, unknown, revoked or expired PIN → 403 `Password is invalid`, album stays locked. Lockout per FR-136-13. | TE-136-04 on success. | R1, D5, D6, S-136-01 … 05. |
| FR-136-06 | Legacy password disabled when the album has codes. "Has codes" means at least one `album_access_codes` row for the album, whatever its status (active, revoked or expired). On such an album the legacy `Hash::check` is never run and the legacy password is refused. An album with zero code rows keeps the legacy path unchanged, propagation included. | Album with codes accepts PINs only; album without code rows behaves exactly as before. | — | Legacy password on an album with codes → 403 `Password is invalid`, even when every code is revoked or expired. | — | R11, D5, S-136-10, S-136-11. |
| FR-136-07 | Per-request revalidation (`AlbumPolicy`). The code id is kept in session key `unlocked_album_access_codes` (map album id → code id). `isUnlocked()` and `getUnlockedAlbumIDs()` validate each mapped code row on every request (exists, belongs to the album, `revoked_at === null`, `expires_at === null || expires_at > now`); invalid entries do not unlock and are omitted (and may be dropped). Legacy session ids keep the old session-only behaviour. | Active code keeps the album unlocked and listed across requests; all consumers of `getUnlockedAlbumIDs()` (query policies, thumbnails, listings, downloads, frame, RSS, embed) see the same answer. | Row must exist, `album_id` must match the album, status active and not expired. | Revoked, expired, deleted or mismatched entry → album not unlocked on that request. | — | R6, D6, NFR-136-02, NFR-136-04, S-136-06, S-136-07, S-136-14, S-136-30. |
| FR-136-08 | No propagation and isolation. The PIN path never calls `propagate()`, whatever `enable_propagate_unlock_option` is set to. Lookups are scoped by `album_id`; the same PIN digits on two albums are two independent rows with different lookups, unlocked and revoked independently. | Unlock of album A leaves every other album unchanged. | — | A PIN of album B presented for album A finds no row → 403. | — | R7, D7, S-136-08, S-136-09. |
| FR-136-09 | Revocation. Sets `revoked_at = now` on the selected codes of the album; idempotent (already revoked keeps its original timestamp); other codes of the album are untouched; effective at the next request even for already unlocked sessions (FR-136-07). REST `POST /api/v2/AccessCode::revoke` takes `album_id` + `code_ids` (1 … 500 distinct integers); CLI `access-codes:revoke` (CLI-136-03). | Codes revoked; response returns the updated metadata. | Unknown id, id of another album, empty list or more than 500 ids → 422 (CLI non-zero), nothing changed. | — | TE-136-02. | R1, R6, D8, S-136-04, S-136-05, S-136-06, S-136-22. |
| FR-136-10 | Expiry. `expires_at` nullable; NULL means never; expired when `now >= expires_at` (equality is expired), compared in UTC. Enforced at unlock and on every request revalidation. | Unexpired or NULL: code usable. | On creation, `expires_at` must parse and be after now, else 422. | Expired: behaves as revoked — 403 at unlock, not unlocked per request, `status = expired` in metadata. | — | R4, R6, D8, S-136-03, S-136-07. |
| FR-136-11 | Hard deletion. Removes the code row; effective at the next request; the album's other codes are untouched. Deleting an album deletes all its codes (cascade, plus explicit delete in the album delete path, D16). Revoke keeps the row; delete does not. | REST `POST /api/v2/AccessCode::delete` (`album_id` + `code_ids`) and album deletion remove rows; plaintext PIN never available for deleted rows. | Unknown or foreign id, empty or > 500 ids → 422, nothing deleted. | — | TE-136-02. | R1, D8, D16, NFR-136-09, S-136-22, S-136-28. |
| FR-136-12 | Tracking fields. `use_count` (default 0), `first_seen_at` (nullable) and `last_seen_at` (nullable) exist in the schema and are exposed as metadata in list/export/resources. What updates them is decided in **Q-136-04**; until resolved no behaviour may depend on them. | Per Q-136-04. | — | — | — | R1, D12, Q-136-04, S-136-27. |
| FR-136-13 | Failed-attempt lockout. Per IP + album limiter on the PIN unlock path, on top of the existing route `throttle:10,1`; counts failed PIN attempts (wrong, unknown, revoked, expired); the attempt is counted before any lookup/bcrypt; once tripped, further attempts are refused with 429 before verification. A successful unlock clears the counter. Other IPs and other albums are unaffected. Threshold and window follow **Q-136-03**. | Below threshold: normal 403 for failures. | — | 429 once tripped, until the window expires. | TE-136-03. | R12, D9, Q-136-03, S-136-26. |
| FR-136-14 | URL parameter path (risk). `App\Http\Middleware\UnlockWithPassword` (`?password=`) can reach `Unlock::do()` with a request value; it must never accept a PIN (a PIN in a URL would leak in referrers, proxy logs and server logs). It runs the legacy password check only (`allow_access_codes: false`), and an album with code rows cannot be unlocked through the URL parameter. Albums without code rows keep the existing middleware behaviour and its own 10-per-60-seconds limiter. | Legacy `?password=` on an album without codes works as before. | — | `?password=<valid PIN>` leaves the album locked; no code session entry is created. | Existing middleware warning line unchanged. | Risk, D14, S-136-12. |
| FR-136-15 | Gated resources. Every check that goes through `AlbumPolicy` (`canAccess`, `isPubliclyOpen`, downloads, full-photo access, `Album::head`/`Album::photos`, `/api/v2/Zip`) and every listing/thumbnail path that consumes `getUnlockedAlbumIDs()` stays gated by a valid PIN session for a PIN-protected album, using the public permission's grants once unlocked. The invariant of `tests/Feature_v2/Album/PasswordDownloadBypassTest.php` holds for PIN albums. | After a valid PIN unlock and with the grants set on the public permission, ZIP download and full-photo access work; without the grants they remain refused. | — | Before unlock (or with a revoked/expired code) ZIP and full-photo access are refused as any locked album. | — | G5, D6, NFR-136-04, S-136-13. |
| FR-136-16 | REST admin endpoints under `/api/v2` (API-136-01 … 06): `GET /AccessCode::list`, `POST /AccessCode::create`, `POST /AccessCode::revoke`, `POST /AccessCode::delete`, `GET /AccessCode::export`, `POST /AccessCode::import`. Every request resolves the album from `album_id` and authorises with `Gate::check(AlbumPolicy::CAN_CHANGE_PROTECTION_POLICY, [AbstractAlbum::class, $album])`; only regular albums are accepted. | Allowed user gets the response: list page, creation resource with plaintext PINs once, updated metadata, empty success, CSV, import result. | Missing/unknown `album_id`, bad field values → 422. | Gate false → 403; non-regular album → 422; unauthenticated as per existing v2 route conventions. | TE-136-01, TE-136-02. | R9, D10, S-136-20, S-136-21. |
| FR-136-17 | Artisan admin commands (CLI-136-01 … 05): `access-codes:generate`, `access-codes:list`, `access-codes:revoke`, `access-codes:export`, `access-codes:import`. Non-interactive; exit 0 on success, non-zero on refusal (unknown/non-public/non-regular album, validation, guard, unknown code). `generate` prints the plaintext PINs once; `list` and `export` never print a PIN. Commands and REST share one service (S-136-31). | Command runs and prints table or CSV as specified. | Invalid option values → message and non-zero exit, nothing written. | Service failure → non-zero exit, transaction rolled back. | TE-136-01, TE-136-02. | R9, D10, D11, S-136-25, S-136-31. |
| FR-136-18 | Plaintext once, metadata afterwards. Plaintext `pin` is returned only by creation (API create response and CLI generate output; import output only if Q-136-05 picks generation). `GET /AccessCode::list`, export, all resources, Artisan `list`/`export`, logs and the database never contain the plaintext PIN; resources, list and export never contain `code_hash` or `code_lookup`. CSV follows D11 (fixed columns, quoting, formula neutralisation). | Operator copies the PINs at creation; later listings/exports show metadata only. | — | — | TE-136-01/02 never contain PIN, hash or lookup. | R5, D11, NFR-136-03, NFR-136-12, S-136-18, S-136-23. |
| FR-136-19 | Import (`POST /api/v2/AccessCode::import`, `access-codes:import`): semantics pending **Q-136-05**. Nothing is implemented until the question is answered; the plan and tasks keep this increment blocked on that ID. | Per Q-136-05. | Per Q-136-05. | Per Q-136-05. | TE-136-01/02 as applicable. | Brief, Q-136-05, S-136-24. |
| FR-136-20 | No UI in this increment. Backend only (R9): no Vue/TypeScript/v7/v8 change and no new translation strings. The existing album unlock dialog is reused unchanged (UI-136-01); the future admin panel is a mock-up only (UI-136-02). | The unlock dialog posts a 6-digit PIN to `Album::unlock` and unlocks. | — | Dialog shows the existing generic error on 403 and any throttle message on 429. | — | R9, D13. |
| FR-136-21 | Album kinds. Only regular albums (`Album`) accept codes; smart albums, the root album, Unsorted, tag albums and person albums are refused (422 / CLI non-zero) because they have no public permission. An album without a public permission (private) is refused the same way (FR-136-04). | Regular public album accepted. | Non-regular or non-public album → 422, no row, permission untouched. | — | — | N4, D1, D4, mirrors Feature 133 FR-133-04, S-136-16. |

## Non-Functional Requirements

| ID | Requirement | Driver | Measurement | Dependencies | Source |
|----|-------------|--------|-------------|--------------|--------|
| NFR-136-01 | An unlock attempt costs one indexed lookup on `(album_id, code_lookup)` and at most one bcrypt check (`Hash::check`), never one bcrypt check per code row of the album. | Latency and brute-force cost with albums holding hundreds of codes. | Feature test with many codes on the album: one lookup query and one `Hash::check` per attempt (`Hash::spy()`, query log). | DO-136-01, `PinGenerator`, `AccessCodeLookup` | D2. |
| NFR-136-02 | Per-request revalidation runs no bcrypt and adds at most one primary-key lookup per PIN-unlocked album in the session (mapped rows loaded in one `whereIn` for `getUnlockedAlbumIDs()`); legacy password sessions add no query. | Every authenticated request goes through `isUnlocked()` / `getUnlockedAlbumIDs()`. | `Hash::shouldNotReceive('check')` on content requests; query count asserted constant with 1 and 50 codes on the album. | `AlbumPolicy` | D6. |
| NFR-136-03 | No secret leakage: the plaintext PIN never appears in the database, application logs, list, export or any response after creation; `code_hash` and `code_lookup` are never serialised or exported. | Privacy and R5. | Feature tests assert DB rows, absent JSON keys, CSV header, and logger calls contain no PIN/hash/lookup. | DO-136-01, DO-136-02, DO-136-03 | R5, D11. |
| NFR-136-04 | Revocation, expiry and deletion are effective on the next request of an already unlocked session; no grace period, no cache in between. | R6. | Feature tests with `travel` after revoke/expiry; the next `Album::head` / `Zip` is refused and `isUnlocked()` is false. | `AlbumPolicy` revalidation | R6, FR-136-07. |
| NFR-136-05 | Brute-force resistance: 6 digits by default; 4-digit batches above 500 codes refused; route `throttle:10,1` kept; per IP+album failed-attempt lockout; identical 403 message and status for wrong, unknown, revoked and expired PINs; lockout counted before verification. | A 6-digit PIN is only 10^6 possibilities per album. | Tests for guard and lockout; code review that the error path is shared. | Q-136-03 | R2, R12, D3, D9. |
| NFR-136-06 | Isolation: a PIN never unlocks another album and never triggers legacy propagation; identical PIN text on two albums stays independent. | R7. | Feature tests with `enable_propagate_unlock_option = true` and two albums. | D7 | R7. |
| NFR-136-07 | `APP_KEY` dependency documented: rotating `APP_KEY` changes every lookup, so all existing PINs stop matching and must be regenerated (bcrypt rows remain but are unreachable). | Operational surprise. | Documented in this spec (D15), the knowledge map and the knowledge/base docs when implemented. | HMAC key | D15. |
| NFR-136-08 | Uniqueness and concurrency: the unique index on `(album_id, code_lookup)` backs generation; collisions are retried; concurrent creates cannot insert the same lookup twice; the 4-digit guard and creation run in one transaction. | Integrity under parallel requests. | Unit/feature tests and code review of the retry loop and transaction. | DO-136-01, DO-136-09 | D2, D3. |
| NFR-136-09 | Cascade and cleanup: deleting an album leaves no `album_access_codes` rows; works on MySQL/MariaDB where FK checks are off during album deletion (explicit delete, D16). | Integrity (Feature 133 D9). | Feature test deleting an album with codes; review of `AlbumsToBeDeletedDTO::executeDelete`. | `AlbumsToBeDeletedDTO` | D16. |
| NFR-136-10 | Backward compatibility: albums with zero code rows behave exactly as before (legacy password, propagation, `?password=`); sessions unlocked with a legacy password keep session-only semantics; existing password/unlock/download suites stay green. | No regression for existing installations. | Existing tests plus new cases (S-136-11, S-136-12, S-136-13). | D5, D6, D14 | — |
| NFR-136-11 | Repo quality conventions: tests red first; `AbstractTestCase` for Unit, `BaseApiWithDataTest` for Feature_v2; SPDX header on new PHP files; `vendor/bin/php-cs-fixer fix`; `make phpstan`; no new library; SQLite test database plus MySQL/MariaDB index compatibility (`char(24)` + `char(64)` unique key fits within InnoDB limits). | Project practice. | Quality gate commands in plan/tasks. | — | AGENTS.md. |
| NFR-136-12 | CLI and CSV robustness: commands are non-interactive; exit code 0 on success and non-zero on refusal; output is UTF-8, RFC 4180 quoted, deterministic column order; spreadsheet formula prefixes neutralised; `list`/`export` never print a PIN. | Operator safety and scripting. | Unit tests on the CSV builder and console command tests. | DO-136-09 | D11, D17. |

## UI / Interaction Mock-ups

### UI-136-01 – Album unlock dialog (existing v7/v8 dialog, reused unchanged)

```
+--------------------------------------------------------------+
|  Summer 2026                                             [×] |
|                                                              |
|  This album is protected.                                    |
|                                                              |
|  ┌────────────────────────────────────────────────────────┐  |
|  │ Password                                    ••••••     │  |
|  └────────────────────────────────────────────────────────┘  |
|                                                              |
|                              [ Unlock ]                      |
|                                                              |
|  ⚠ Password is invalid.                                      |
+--------------------------------------------------------------+
  v7/v8 existing album unlock dialog: no front-end change in this
  increment (FR-136-20). It posts the entered value as `password` to
  POST /api/v2/Album::unlock. A 6-digit PIN from the operator's sheet
  is accepted there; the album's legacy password is refused once the
  album has codes (FR-136-06). The dialog keys off the public
  permission's password, which holds the unusable dummy hash (D4).
  [ Unlock ] with a valid PIN returns success and the album opens.
  ⚠ 403 wrong/revoked/expired PIN: "Password is invalid."
  ⚠ 429 after too many failures (FR-136-13, Q-136-03): existing
  throttle message, e.g. "Too many attempts, try again later."
```

### UI-136-02 – Future admin panel (mock-up only, NOT built in this increment)

```
+------------------------------------------------------------------------------+
| Album: Summer 2026  ›  Access codes             [ future UI — not in build ] |
+------------------------------------------------------------------------------+
|  [ + Generate codes ]   Protected by PIN codes · legacy password off         |
|                                                                              |
|  12 active · 3 expired · 1 revoked                      [ Revoke selected ]  |
| +---+------+------------------+----------+-----------+--------+------------+ |
| |[ ]| Label| PIN              | Expires  | Status    | Used   | Last seen  | |
| +---+------+------------------+----------+-----------+--------+------------+ |
| |[ ]| Alice| — shown once —   | never    | active    | 4      | 21 Dec     | |
| |[ ]| Bob  | — shown once —   | 31 Dec   | active    | 1      | 20 Dec     | |
| |[ ]| Flyer| — shown once —   | 12 Dec   | expired   | 7      | 12 Dec     | |
| |[ ]| Old  | — shown once —   | never    | revoked   | 0      | —          | |
| +---+------+------------------+----------+-----------+--------+------------+ |
|  PINs are displayed only in the creation dialog / CSV; they cannot be shown   |
|  again. Copy them when generated.                                            |
|  [ Export metadata CSV ]   [ Import CSV ]   [ Delete selected ]             |
+------------------------------------------------------------------------------+
  Mock-up only (R9, FR-136-20): this increment ships the backend the panel
  will call — Artisan access-codes:* commands and /api/v2/AccessCode::*
  endpoints. "— shown once —": PINs are never listed again after creation
  (FR-136-18). "Used" / "Last seen" follow Q-136-04. Generation is refused
  with 4 digits above 500 codes (FR-136-03).
```

### UI-136-03 – Artisan generate output (text, CLI-136-01)

```
$ php artisan access-codes:generate 0123456789abcdef01234567 --count=2 --label="Guest list" --expires-at=2027-01-31T23:59:59Z
Album 0123456789abcdef01234567 is now PIN-protected (legacy password disabled).
+----+--------------+--------+---------------------+
| id | label        | pin    | expires_at          |
+----+--------------+--------+---------------------+
| 41 | Guest list 1 | 004271 | 2027-01-31 23:59:59 |
| 42 | Guest list 2 | 918306 | 2027-01-31 23:59:59 |
+----+--------------+--------+---------------------+
These PINs are shown once and cannot be recovered later.
```

## Branch & Scenario Matrix

| Scenario ID | Description / Expected outcome |
|-------------|--------------------------------|
| S-136-01 | Valid active PIN on `POST /api/v2/Album::unlock` succeeds (upstream response, 204); `Album::head` and `Album::photos` then answer 200. |
| S-136-02 | Wrong PIN → 403 `Password is invalid`, album stays locked; identical status and message for an unknown PIN, a malformed/wrong-length value, and `4271` entered for the 6-digit PIN `004271`. |
| S-136-03 | Expired code refused at unlock (403): at `expires_at == now` it is expired; one second before it still unlocks (`travel`). |
| S-136-04 | Revoked code refused at unlock (403). |
| S-136-05 | Individual revoke does not affect other codes: one of three revoked, the other two still unlock. |
| S-136-06 | Revoke after unlock: a session unlocked with code X is refused on the next request after X is revoked; `isUnlocked()` is false. |
| S-136-07 | Expiry after unlock: the code expires while the session holds it; the next request is refused. |
| S-136-08 | No fan-out: with `enable_propagate_unlock_option` on, a PIN unlock of album A leaves album B locked, even when B's legacy password equals the same digit string. |
| S-136-09 | Cross-album isolation: a code of album B never unlocks album A; the same PIN digits on two albums are two independent rows (lookups differ by album id). |
| S-136-10 | Legacy password rejected for an album with codes, including when every code is revoked or expired; the legacy value returns 403. |
| S-136-11 | Album with zero code rows: legacy password, propagation and `?password=` behave exactly as before. |
| S-136-12 | `?password=<valid PIN>` with `unlock_password_photos_with_url_param` on never unlocks; an album with code rows cannot be unlocked through the URL parameter. |
| S-136-13 | ZIP download (`/api/v2/Zip`) and full-photo access stay gated by the PIN: refused before unlock, allowed after a valid PIN unlock when the public permission grants them, refused without the grants; `PasswordDownloadBypassTest` stays green. |
| S-136-14 | Per-request revalidation runs no bcrypt and adds at most one primary-key lookup per PIN-unlocked album; `getUnlockedAlbumIDs()` contains only albums whose code still validates. |
| S-136-15 | First code protects the album: a public album without a password gains a random unusable password hash; anonymous browsing is refused until PIN unlock. An album with a legacy password has it replaced by the dummy; the old password no longer works. |
| S-136-16 | Creation refused (422 / CLI non-zero; nothing written, permission unchanged) for an album without a public permission (private album) and for non-regular albums (smart, tag, person, root, Unsorted). |
| S-136-17 | Validation matrix: `digits=4` with `count=501` refused, with `count=500` accepted; `digits` outside 4 … 10, `count` 0 or 1001, label over 100 chars, past or unparseable `expires_at` → 422 (CLI non-zero); no rows created. |
| S-136-18 | Plaintext revealed once: the create response / CLI output carries `pin`; DB rows contain no plaintext PIN; `GET /AccessCode::list`, export, resources and logs contain no `pin`, `code_hash` or `code_lookup`; leading zeros preserved in generated PINs. |
| S-136-19 | PIN uniqueness: the generator never returns duplicate PINs on one album (collision retried); the same PIN text on another album is accepted; labels are numbered when `count > 1`. |
| S-136-20 | REST authorisation on all six routes: admin allowed; owner with `may_share` allowed; owner without `may_share` 403; any other user 403 even with album access; non-regular album 422. |
| S-136-21 | `GET /AccessCode::list`: album-scoped, newest first, 100 per page, metadata only; missing or unknown `album_id` 422. |
| S-136-22 | Revoke and delete requests: unknown or foreign code id → 422, nothing changed; empty list or more than 500 ids → 422; revoke is idempotent (already revoked keeps its original `revoked_at`); delete removes the row. |
| S-136-23 | Export CSV: fixed header `id,album_id,label,expires_at,revoked_at,use_count,first_seen_at,last_seen_at,created_at,updated_at`; one row per code; RFC 4180 quoting; fields starting with `=`, `+`, `-` or `@` prefixed with `'`; REST sends an attachment, CLI writes stdout or `--output`. |
| S-136-24 | Import (pending Q-136-05): behaviour fixed by the answer to Q-136-05 before implementation; blocked in plan/tasks until then. |
| S-136-25 | Artisan commands: `generate` prints plaintext PINs once, exit 0; validation/guard/unknown album → non-zero with nothing written; `list` metadata only; `revoke` sets `revoked_at` (`--code` and `--all`); `export` writes metadata CSV; `list` and `export` never print a PIN. |
| S-136-26 | Lockout (pending Q-136-03): after the decided number of failures for one IP + album, the next attempt is refused (429) before lookup/bcrypt; other IPs and other albums are unaffected; a successful unlock clears the counter; `throttle:10,1` still applies. |
| S-136-27 | Tracking (pending Q-136-04): `use_count`, `first_seen_at`, `last_seen_at` behave as decided; meanwhile the fields exist in the schema and are returned as metadata. |
| S-136-28 | Album deleted: its code rows are gone (cascade / explicit delete path), and a session mapping one of them no longer unlocks anything. |
| S-136-29 | Album made private after codes exist: PIN unlock is refused as for any album without a public permission; codes are kept; making the album public again restores PIN gating with the existing dummy hash. |
| S-136-30 | Session tampering: a session map entry pointing album A to a code of album B is treated as not unlocked. |
| S-136-31 | REST and Artisan share one service: same validation outcomes, dummy-password side effect, 4-digit guard and log lines. |

## Test Strategy

- **Unit:** `tests/Unit/AccessCode/PinGeneratorTest.php` (digit lengths, leading zeros, 4 … 10 range, 4-digit batch guard boundary 500/501, collision retry helper), `AccessCodeLookupTest.php` (HMAC-SHA256 with `APP_KEY`, deterministic, 64 lowercase hex, album-scoped, differs from the PIN), `AccessCodeCsvTest.php` (header, quoting, formula neutralisation, no secret columns).
- **Feature_v2 (`BaseApiWithDataTest`, red first):** `tests/Feature_v2/AccessCode/AccessCodeGenerationTest.php` (dummy password on first codes, legacy replacement, refusals, validation matrix, labels, plaintext once, logs), `AlbumAccessCodeUnlockTest.php` (valid/wrong/expired/revoked, same error, other codes unaffected, legacy rejected, no fan-out, isolation, legacy unchanged), `AlbumAccessCodeSessionTest.php` (revoke-after-unlock, expiry-after-unlock, mapping mismatch, `getUnlockedAlbumIDs`, no bcrypt per request, query count, album deletion), `AlbumAccessCodeDownloadTest.php` (ZIP and full photo gated; `PasswordDownloadBypassTest` rerun), `AlbumAccessCodeLockoutTest.php` (after Q-136-03), `AccessCodeAdminTest.php` (authorisation matrix, list, create, revoke, delete), `AccessCodeExportTest.php`, `AccessCodeImportTest.php` (after Q-136-05), `AlbumAccessCodeTrackingTest.php` (after Q-136-04).
- **Middleware:** extend `tests/Unit/Middleware/UnlockWithPasswordTest.php` (PIN never accepted via `?password=`; legacy unchanged; album with codes never unlocked via URL).
- **Artisan commands:** `tests/Unit/Console/Commands/AccessCodeCommandsTest.php` (`AbstractTestCase` + `DatabaseTransactions`, `$this->artisan(...)->expectsOutputToContain(...)->assertExitCode(...)`).
- **REST API (v2):** all routes under `/api/v2`, calls use the inherited `postJson` / `getJsonWithData` helpers; `Gate::check(...)` covered through real owner/admin/other users.
- **Frontend (v7/v8):** none changed. Optional manual pass: enter a PIN in the existing unlock dialog and confirm the album opens, a revoked PIN stops an already-open tab on next request, and a wrong PIN shows the existing error.
- **Docs/Contracts:** no TypeScript transform (no resources used by the front-end in this increment); knowledge map and roadmap updated at implementation.

## Interface & Contract Catalogue

### Domain Objects

| ID | Description | Modules |
|----|-------------|---------|
| DO-136-01 | Table `album_access_codes`: `id` bigint auto-increment PK; `album_id` char(24) FK `base_albums.id` ON DELETE CASCADE; `code_lookup` char(64) NOT NULL; `code_hash` string NOT NULL; `label` string(100) nullable; `expires_at` timestamp nullable; `revoked_at` timestamp nullable; `use_count` unsigned int default 0; `first_seen_at` timestamp nullable; `last_seen_at` timestamp nullable; `created_at`, `updated_at`. Unique `(album_id, code_lookup)`, index `(album_id, id)`. Model `App\Models\AlbumAccessCode` (UTC times, album relation, `isRevoked()`, `isExpired()`, `isActive()`, `existsForAlbum(string $album_id)`). | migration, model |
| DO-136-02 | `AccessCodeResource`: `id`, `album_id`, `label` (nullable), `status` (`active` \| `expired` \| `revoked`, computed), `expires_at`, `revoked_at`, `use_count`, `first_seen_at`, `last_seen_at`, `created_at`, `updated_at`. Never `pin`, `code_hash`, `code_lookup`. `AccessCodePageResource`: `items`, `current_page`, `last_page`, `total`, 100 per page. | API v2 resources |
| DO-136-03 | `AccessCodeCreationResource`: `codes` = list of `CreatedAccessCodeResource` (`AccessCodeResource` fields + `pin`, plaintext, returned only here); also `album_id`, `legacy_password_disabled` (bool). Used by `AccessCode::create` (and import when Q-136-05 generates codes). | API v2 resources |
| DO-136-04 | `CreateAccessCodesRequest`: `album_id` (required, char 24, exists in `base_albums`), `count` (integer 1 … 1000, default 1), `digits` (integer 4 … 10, default 6), `label` (nullable string ≤ 100), `expires_at` (nullable date, after now). Extra rule: `digits = 4` with `count > 500` refuses. | API v2 request |
| DO-136-05 | `ListAccessCodesRequest`: `album_id` (required), `page` (integer ≥ 1, optional). | API v2 request |
| DO-136-06 | `RevokeAccessCodesRequest` and `DeleteAccessCodesRequest`: `album_id` (required), `code_ids` (array 1 … 500 of distinct integers, all belonging to the album). | API v2 requests |
| DO-136-07 | `ExportAccessCodesRequest`: `album_id` (required). `ImportAccessCodesRequest`: `album_id` (required), plus the fields fixed by Q-136-05. | API v2 requests |
| DO-136-08 | `App\Actions\AccessCode\PinGenerator` (pure: `generate(int $digits): string`, `assertBatchAllowed(int $digits, int $count): void`), `AccessCodeLookup::for(string $album_id, #[\SensitiveParameter] string $pin): string`, and `App\Services\AccessCode\AccessCodeService` shared by REST and Artisan: `generate`, `list`, `revoke`, `delete`, `exportCsv`, `import` (pending Q-136-05), `dummyPassword()`. | actions, services |
| DO-136-09 | `AlbumPolicy`: `UNLOCKED_ALBUM_ACCESS_CODES_SESSION_KEY = 'unlocked_album_access_codes'`, `unlock(BaseAlbum\|BaseAlbumImpl $album, ?int $access_code_id = null)`, `isUnlocked()` and `getUnlockedAlbumIDs()` revalidating code rows (D6), `dropStaleAccessCodeEntries()` helper. | policies, session |
| DO-136-10 | `App\Actions\Album\Unlock::do(BaseAlbum $album, #[\SensitiveParameter] string $password, bool $allow_access_codes = true)`: PIN branch (D5) when `$allow_access_codes` and the album has code rows; legacy branch otherwise; `propagate()` never called on the PIN branch. `UnlockWithPassword` passes `false` (FR-136-14). | actions, middleware |

### API Routes / Services

| ID | Transport | Description | Notes |
|----|-----------|-------------|-------|
| API-136-01 | REST GET `/api/v2/AccessCode::list?album_id=&page=` | Metadata page of the album's codes, newest first, 100 per page. | Gate `CAN_CHANGE_PROTECTION_POLICY`; `ListAccessCodesRequest`, `AccessCodePageResource`; FR-136-16, FR-136-18. |
| API-136-02 | REST POST `/api/v2/AccessCode::create` | Creates `count` codes on the album; sets the dummy password on the first codes; returns plaintext PINs once. | `CreateAccessCodesRequest`, `AccessCodeCreationResource`; 422 for non-public/non-regular album or validation; FR-136-03, FR-136-04, FR-136-18. |
| API-136-03 | REST POST `/api/v2/AccessCode::revoke` | Sets `revoked_at` on `code_ids`; idempotent; returns updated metadata. | `RevokeAccessCodesRequest`; FR-136-09. |
| API-136-04 | REST POST `/api/v2/AccessCode::delete` | Hard-deletes `code_ids`; returns 204/empty success. | `DeleteAccessCodesRequest`; FR-136-11. |
| API-136-05 | REST GET `/api/v2/AccessCode::export?album_id=` | Metadata-only CSV attachment (D11). | `ExportAccessCodesRequest`; FR-136-18, NFR-136-12. |
| API-136-06 | REST POST `/api/v2/AccessCode::import` | Bulk import. | Semantics pending Q-136-05; not implemented until resolved; FR-136-19. |
| API-136-07 | Existing `POST /api/v2/Album::unlock` (upstream route, `throttle:10,1`) | Same route and request; accepts a PIN for an album with codes via `Unlock::do()`; no UI or route change. | FR-136-05, FR-136-06, FR-136-13. |

### CLI Commands / Flags

| ID | Command | Behaviour |
|----|---------|-----------|
| CLI-136-01 | `php artisan access-codes:generate {album_id} {--count=1} {--digits=6} {--label=} {--expires-at=}` | Creates codes via the shared service; prints a table `id, label, pin, expires_at` with the plaintext PIN once; sets the dummy password on first codes; exit 0 on success; non-zero and nothing written on refusal (unknown/non-public/non-regular album, validation, 4-digit guard). |
| CLI-136-02 | `php artisan access-codes:list {album_id} {--format=table} {--page=1}` | Prints metadata only (`id, label, status, expires_at, revoked_at, use_count, first_seen_at, last_seen_at, created_at`), newest first, 100 per page; `--format=csv` prints the same columns as CSV. Never prints a PIN or hash. |
| CLI-136-03 | `php artisan access-codes:revoke {album_id} {--code=*} {--all}` | Revokes the given code ids or every active code of the album; prints the number revoked; non-zero if nothing matched or an id is unknown/foreign. |
| CLI-136-04 | `php artisan access-codes:export {album_id} {--output=}` | Writes the metadata CSV (same columns as API-136-05) to stdout or to `--output` path; exit 0; non-zero on unknown album or unwritable file. |
| CLI-136-05 | `php artisan access-codes:import {album_id} {file} {--digits=6}` | Bulk import; semantics pending Q-136-05; not implemented until resolved. |

### Telemetry Events

| ID | Event name | Fields / Redaction rules |
|----|------------|---------------------------|
| TE-136-01 | Log line `info` on code creation (`access_codes.created`) | Actor (`user:<id>` or `artisan`), `album_id`, `count`, `digits`, `code_ids`, `expires_at` (nullable); never the PIN, `code_lookup` or `code_hash`. |
| TE-136-02 | Log line `info` on revoke / delete (`access_codes.revoked`, `access_codes.deleted`) | Actor, `album_id`, `code_ids`, outcome count; never a PIN. |
| TE-136-03 | Log line `warning` when the failed-attempt lockout trips (`access_codes.lockout`) | `ip`, `album_id`, failure count; never the attempted value. |
| TE-136-04 | Log line `info` on successful PIN unlock (`access_codes.unlocked`) | `album_id`, `code_id`; never the PIN or its lookup. |

### Fixtures & Sample Data

| ID | Path | Purpose |
|----|------|---------|
| FX-136-01 | `tests/Samples/access-codes-export.csv` | Metadata-only export sample (header + two rows), used by export and import tests; contains no `pin`/`code_hash`/`code_lookup` columns. |

### UI States

| ID | State | Trigger / Expected outcome |
|----|-------|---------------------------|
| UI-136-01 | Album unlock dialog (existing, reused) | Visitor opens a PIN-protected album: dialog asks for the password; entering a valid PIN unlocks; legacy password refused; wrong/revoked/expired shows "Password is invalid."; repeated failures show the throttle message. |
| UI-136-02 | Future admin panel (mock-up only, not built) | Operators manage codes for one album: generate, list metadata, revoke/delete, export, import; PINs shown only at creation. |
| UI-136-03 | Artisan generate output (CLI) | `access-codes:generate` prints plaintext PINs once with a warning that they cannot be recovered. |

## Telemetry & Observability

- TE-136-01 … TE-136-04 are plain `Log::info` / `Log::warning` lines through the existing logging stack; no new event bus, no analytics.
- Redaction: the plaintext PIN, `code_lookup` and `code_hash` never appear in any log line, exception message or response other than the one-time creation output (FR-136-18, NFR-136-03). Validation errors reference field names only.
- Unlock failures return the existing `UnauthorizedException('Password is invalid')`; the lockout trip is the only place the IP is logged (TE-136-03).
- The per-code tracking counters live in `album_access_codes` (FR-136-12) rather than in telemetry events.

## Documentation Deliverables

- Roadmap: Feature 136 row (not edited in this docs-only pass; scope limited to this folder).
- Knowledge map: `AlbumAccessCode`, `PinGenerator`, `AccessCodeLookup`, `AccessCodeService`, `Unlock::do()` PIN branch, `AlbumPolicy` second session key and revalidation, `/api/v2/AccessCode::*` routes, `access-codes:*` commands.
- ADR: create `ADR-136-01` (lookup+bcrypt at-rest scheme, dummy public password, per-request session revalidation) if the analysis gate treats it as architecturally significant.
- Follow-up spec/increment for link tokens (`?code=<long token>`, R8) and for the admin panel (UI-136-02).
- Operator note: rotating `APP_KEY` invalidates all existing PINs (NFR-136-07, D15).

## Fixtures & Sample Data

- FX-136-01 `tests/Samples/access-codes-export.csv` (metadata-only sample: header + two rows). Tests otherwise build albums/users with the existing Feature_v2 fixtures and factories.

## Spec DSL

```
domain_objects:
  - id: DO-136-01
    name: album_access_codes
    fields:
      - { name: id, type: bigint, pk: true }
      - { name: album_id, type: char(24), fk: base_albums.id, on_delete: cascade }
      - { name: code_lookup, type: char(64) }
      - { name: code_hash, type: string }
      - { name: label, type: string(100), nullable: true }
      - { name: expires_at, type: timestamp, nullable: true }
      - { name: revoked_at, type: timestamp, nullable: true }
      - { name: use_count, type: unsigned_int, default: 0 }
      - { name: first_seen_at, type: timestamp, nullable: true }
      - { name: last_seen_at, type: timestamp, nullable: true }
      - { name: created_at, type: timestamp }
      - { name: updated_at, type: timestamp }
    indexes:
      - { name: album_access_codes_album_id_code_lookup_unique, columns: [album_id, code_lookup], unique: true }
      - { name: album_access_codes_album_id_id_index, columns: [album_id, id] }
  - id: DO-136-02
    name: AccessCodeResource
    fields: [id, album_id, label, status, expires_at, revoked_at, use_count, first_seen_at, last_seen_at, created_at, updated_at]
  - id: DO-136-03
    name: AccessCodeCreationResource
    fields: [album_id, legacy_password_disabled, codes[AccessCodeResource + pin]]
  - id: DO-136-04
    name: CreateAccessCodesRequest
    fields:
      - { name: album_id, type: string(24), required: true }
      - { name: count, type: integer, constraints: "1..1000", default: 1 }
      - { name: digits, type: integer, constraints: "4..10", default: 6 }
      - { name: label, type: string(100), nullable: true }
      - { name: expires_at, type: date, nullable: true }
  - id: DO-136-05
    name: ListAccessCodesRequest
    fields: [{ name: album_id, required: true }, { name: page, type: integer, constraints: ">=1" }]
  - id: DO-136-06
    name: RevokeAccessCodesRequest | DeleteAccessCodesRequest
    fields: [{ name: album_id, required: true }, { name: code_ids, type: integer[], constraints: "1..500 distinct" }]
  - id: DO-136-08
    name: PinGenerator | AccessCodeLookup | AccessCodeService
  - id: DO-136-09
    name: AlbumPolicy session revalidation
  - id: DO-136-10
    name: Unlock::do with allow_access_codes flag
routes:
  - id: API-136-01
    method: GET
    path: /api/v2/AccessCode::list
  - id: API-136-02
    method: POST
    path: /api/v2/AccessCode::create
  - id: API-136-03
    method: POST
    path: /api/v2/AccessCode::revoke
  - id: API-136-04
    method: POST
    path: /api/v2/AccessCode::delete
  - id: API-136-05
    method: GET
    path: /api/v2/AccessCode::export
  - id: API-136-06
    method: POST
    path: /api/v2/AccessCode::import
cli_commands:
  - { id: CLI-136-01, command: php artisan access-codes:generate }
  - { id: CLI-136-02, command: php artisan access-codes:list }
  - { id: CLI-136-03, command: php artisan access-codes:revoke }
  - { id: CLI-136-04, command: php artisan access-codes:export }
  - { id: CLI-136-05, command: php artisan access-codes:import }
telemetry_events:
  - { id: TE-136-01, event: access_codes.created }
  - { id: TE-136-02, event: access_codes.revoked / access_codes.deleted }
  - { id: TE-136-03, event: access_codes.lockout }
  - { id: TE-136-04, event: access_codes.unlocked }
fixtures:
  - { id: FX-136-01, path: tests/Samples/access-codes-export.csv }
ui_states:
  - { id: UI-136-01, description: Existing album unlock dialog reused, accepts a PIN }
  - { id: UI-136-02, description: Future admin panel (mock-up only) }
  - { id: UI-136-03, description: Artisan generate output with one-time plaintext PINs }
open_questions:
  - Q-136-01
  - Q-136-03
  - Q-136-04
  - Q-136-05
```

## Appendix – Payload and CLI examples

- `POST /api/v2/AccessCode::create` body: `{"album_id": "0123456789abcdef01234567", "count": 2, "digits": 6, "label": "Guest list", "expires_at": "2027-01-31T23:59:59Z"}` → response `{"album_id": "...", "legacy_password_disabled": true, "codes": [{"id": 41, "album_id": "...", "label": "Guest list 1", "pin": "004271", "status": "active", "expires_at": "2027-01-31T23:59:59Z", "revoked_at": null, "use_count": 0, "first_seen_at": null, "last_seen_at": null, "created_at": "...", "updated_at": "..."}, {"id": 42, ..., "label": "Guest list 2", "pin": "918306", ...}]}` (PINs shown once).
- `POST /api/v2/AccessCode::revoke` body: `{"album_id": "0123456789abcdef01234567", "code_ids": [41]}`.
- `POST /api/v2/AccessCode::delete` body: `{"album_id": "0123456789abcdef01234567", "code_ids": [42]}`.
- `GET /api/v2/AccessCode::export?album_id=...` → `text/csv` attachment:
  `id,album_id,label,expires_at,revoked_at,use_count,first_seen_at,last_seen_at,created_at,updated_at`
- `POST /api/v2/Album::unlock` body (existing): `{"album_id": "0123456789abcdef01234567", "password": "004271"}` → 204 with a valid PIN, 403 `{"message": "Password is invalid"}` otherwise.
