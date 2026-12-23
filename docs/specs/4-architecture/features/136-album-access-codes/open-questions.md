# Open Questions – Feature 136

Open questions for [Feature 136](spec.md). Log every high- and medium-impact question here (table row + Question Details entry) before asking the user; see [open-questions-format.md](../../spec-guidelines/open-questions-format.md). Once answered, fold the outcome into [spec.md](spec.md) (and an ADR when architecturally significant), then mark the entry resolved.

## Active Questions

| Question ID | Feature | Priority | Summary | Status | Opened | Updated |
|-------------|---------|----------|---------|--------|--------|---------|
| ~~Q-136-01~~ | 136 | Medium | Codes and sub-albums: per-album only, codes may be attached to any regular album including a sub-album, nothing inherits (A); a parent's PIN covers its descendants downwards (B); codes only on albums without sub-albums (C) | Resolved (Option A; implemented 2026-12-22) | 2026-12-22 | 2026-12-22 |
| ~~Q-136-02~~ | 136 | High | Can an album mix the legacy shared password and PINs? | Resolved (no; settled by owner 2026-12-22: an album with any code row refuses the legacy password and its first codes replace the password with a random unusable dummy — spec R10, R11, D4, D5, FR-136-04, FR-136-06) | 2026-12-22 | 2026-12-22 |
| ~~Q-136-03~~ | 136 | Medium | Failed-attempt lockout threshold and window: 5 failures per IP + album per 15 minutes, 429 before lookup/bcrypt (A); 10 failures per 15 minutes (B); progressive backoff (C) | Resolved (Option A; implemented 2026-12-22) | 2026-12-22 | 2026-12-22 |
| ~~Q-136-04~~ | 136 | Medium | What `use_count`, `first_seen_at`, `last_seen_at` track: successful unlocks only (A); unlock count + last_seen_at refreshed at most every 5 minutes on authenticated requests (B); every authorized request (C) | Resolved (Option B; implemented 2026-12-22) | 2026-12-22 | 2026-12-22 |
| ~~Q-136-05~~ | 136 | Medium | What `access-codes:import` / `AccessCode::import` imports: CSV of `label,expires_at` rows that generates new PINs shown once (A); CSV of `label,pin,expires_at` with admin-chosen PINs, hashed on import (B); metadata-only export re-imported onto existing rows (C) | Resolved (Option A, simplified; implemented 2026-12-22) | 2026-12-22 | 2026-12-22 |

## Question Details

### Q-136-01 — Codes and sub-albums

**Context.** Lychee albums nest. A parent's public permission controls the parent; children are listed through an unlocked parent because the query policies receive `AlbumPolicy::getUnlockedAlbumIDs()`, while a direct link to a sub-album is checked against that sub-album's own public permission (`AlbumPolicy::canAccess()` → `isPubliclyOpen()`). The settled decision R7 says a PIN never unlocks any other album and the PIN path never calls `propagate()`. This question is not about cross-album fan-out; it is whether a code may be attached to a sub-album at all, and whether a parent's PIN should ever stand in for a sub-album's own protection.

**Option A (recommended): per-album only; codes may be attached to any regular album, including a sub-album.**
- Idea: one code row gates exactly the album it belongs to. A sub-album of a PIN-unlocked parent is listed and browsed through that parent as today (the parent's id is in `getUnlockedAlbumIDs()` while its code is valid). Opening a sub-album directly follows the sub-album's own public permission and its own codes, if any. Nothing is inherited in either direction.
- Spec impact: FR-136-05, FR-136-07, FR-136-08, D7; no tree column, no ancestor walk on revalidation; revoking the parent's code removes its id from `getUnlockedAlbumIDs()` on the next request.
- Pros: ✅ consistent with R7 as written; ✅ one row = one album, revalidation stays one primary-key lookup per album; ✅ sharing a whole tree is just issuing one code per album.
- Cons: ❌ sharing a tree with 10 sub-albums means issuing 10 codes per person (or accepting that sub-albums have their own protection).

**Option B: a parent's PIN covers its descendants.**
- Idea: when the parent is unlocked with a PIN, its descendants are treated as unlocked too; a child's own PIN still never unlocks the parent.
- Spec impact: would relax R7 for descendants; `isUnlocked()` / `getUnlockedAlbumIDs()` would walk ancestors for every album on every request; new definition of which descendants are covered.
- Pros: ✅ one PIN per person for a whole tree; ✅ convenient for deep albums.
- Cons: ❌ contradicts "a PIN must never unlock any other album (no propagation)" as worded; ❌ ancestor lookup per check (cost grows with depth); ❌ a child's own protection becomes moot while the parent's code is active; ❌ revoking one person's code locks the whole tree at once.

**Option C: codes only on albums that have no sub-albums (or top-level albums only).**
- Idea: creation on an album that has children is refused (422 / CLI non-zero).
- Spec impact: FR-136-04/FR-136-21 gain an album-tree check and a new refusal case.
- Pros: ✅ removes the question from the operator's mind; ✅ no ambiguity about trees.
- Cons: ❌ artificial restriction that depends on mutable album structure (an album can gain children after codes were issued); ❌ top-level-only would forbid sharing one sub-album with its own list; ❌ one more rule to test and explain.

**Next action.** Owner to pick A, B or C; update FR-136-05/07/08, D7 and the plan/tasks before I3 starts.

### ~~Q-136-02~~ — Legacy password and PINs on the same album

**Resolution.** Settled by the owner on 2026-12-22 (do not re-open). No mixing: an album has either its legacy shared password (no code rows) or PIN codes. Adding the first code sets the album's public-permission password to a random 64-character value that is hashed and discarded (an unusable dummy password), replacing any legacy password; from the first code row onward, the legacy `Hash::check` path is never run for that album and the old password is refused, even if every code is later revoked or expired. Normative outcome: spec R10, R11, D4, D5, FR-136-04, FR-136-06, S-136-10, S-136-15. The front-end unlock dialog and `isPubliclyOpen()` keep keying off the non-null password, so no UI change is needed. Deleting every code row is the only way back to the legacy path (a dummy hash is still in place; the owner sets a new password).

**Context.** The brief settles that an album carrying any access codes must not accept the legacy shared password, while Lychee's gating keys off the public permission's password being non-null. The question was whether an album could deliberately run both mechanisms side by side (legacy password for some recipients, PINs for others).

### Q-136-03 — Failed-attempt lockout threshold and window

**Context.** `POST /api/v2/Album::unlock` already carries the route middleware `throttle:10,1` (10 requests per minute per IP, shared across albums). The brief settles a second failed-attempt lockout per IP + album on top of it, counted before verification, but not the number N nor the window. A 6-digit PIN has a space of 10^6 per album.

**Option A (recommended): 5 failed attempts per IP + album within 15 minutes.**
- Idea: a named limiter key `access_code_unlock:<ip>|<album_id>`; failures (wrong, unknown, revoked, expired) hit it before lookup/bcrypt; once the count exceeds 5, further attempts answer 429 without verification until the 15-minute window decays; a successful unlock clears the key; other albums and IPs are untouched. TE-136-03 logs the trip without the attempted value.
- Spec impact: FR-136-13, D9, NFR-136-05; constants `MAX_ATTEMPTS = 5`, `DECAY_SECONDS = 900` alongside the existing `UnlockWithPassword` pattern.
- Pros: ✅ 5 per 15 min ≈ 480 guesses per day per IP and album against 10^6 possibilities; ✅ lockout is per album, so the route-level 10/min stays independent; ✅ cheap cache counter, counted before bcrypt like the URL middleware does.
- Cons: ❌ several people behind one NAT IP share the counter and could lock each other out of one album for 15 minutes; ❌ a typo-prone recipient waits for the window.

**Option B: 10 failed attempts per 15 minutes.**
- Idea: same as A with a threshold of 10.
- Spec impact: same as A, constants `MAX_ATTEMPTS = 10`, `DECAY_SECONDS = 900`.
- Pros: ✅ mirrors the route throttle value (10/min); ✅ fewer accidental lockouts on shared IPs; ✅ still ≈ 960 guesses per day per IP and album.
- Cons: ❌ twice as many guesses as A before any slow-down beyond the route throttle.

**Option C: progressive delay (exponential backoff) per IP + album.**
- Idea: each failure makes the next attempt answer 429 with a growing `Retry-After` (1 s, 2 s, 4 s, … capped), reset on success.
- Spec impact: FR-136-13, D9; requires storing a counter and a next-allowed timestamp in the cache; tests must travel time.
- Pros: ✅ almost no collateral lockout for shared IPs; ✅ still slows guessing quickly.
- Cons: ❌ more state and more complex tests; ❌ a 6-digit PIN still falls in hours by a distributed attacker, so the benefit over A/B is modest; ❌ less consistent with the existing fixed-window limiters in the repo.

**Next action.** Owner to pick A, B or C (and N/window if not A); update FR-136-13, D9 and unblock T-136-11.

### Q-136-04 — What the tracking counters mean

**Context.** The brief requires per-person tracking and gives the columns `use_count`, `first_seen_at`, `last_seen_at`, but not what increments them. A PIN session is revalidated on every request. Counting every request adds a database write to the hot read path for every API call (album listing, each photo request, downloads); counting only unlock attempts keeps writes at the unlock endpoint but measures "times this PIN was entered", not pages viewed.

**Option A (recommended): successful unlocks only.**
- Idea: on each successful `POST /api/v2/Album::unlock` with a code: `use_count = use_count + 1`; `first_seen_at` set once (first success); `last_seen_at = now` on every success. Revalidation on later requests writes nothing.
- Spec impact: FR-136-05, FR-136-12; the update happens in the PIN branch of `Unlock::do()` in the same transaction as the session write.
- Pros: ✅ zero writes on the read path; ✅ answers "how many times did this person come back, and when last"; ✅ trivial to test.
- Cons: ❌ does not count pages, photos or downloads viewed; ❌ one continuous browser session counts as one use.

**Option B: unlock count plus presence.**
- Idea: as A for `use_count` and `first_seen_at`; `last_seen_at` is also refreshed when the code session validates a request, at most once every 5 minutes per code (guarded by a cache key so the row is written only once per window).
- Spec impact: FR-136-07 and FR-136-12; revalidation gains a conditional write with a cache guard.
- Pros: ✅ "last seen" reflects actual browsing without a write per request; ✅ still bounded write cost.
- Cons: ❌ one more cache key and clock-sensitive test; ❌ "use" stays unlock-scoped, which may confuse operators reading "used 4 times".

**Option C: every authorized request.**
- Idea: every request whose code session validates increments `use_count` and sets `last_seen_at` (and `first_seen_at` on the first); `use_count` becomes a request counter.
- Spec impact: FR-136-07, FR-136-12; revalidation writes to the row on each request.
- Pros: ✅ literal "how often they viewed" down to requests; ✅ no extra cache key.
- Cons: ❌ a row write per API call per album (thumbnail loads, downloads, polling), contention on hot rows; ❌ revalidation stops being read-only (NFR-136-02 would need to allow a write); ❌ numbers hard to interpret (one page view = many requests).

**Next action.** Owner to pick A, B or C; update FR-136-07/FR-136-12, D12 and unblock T-136-18.

### Q-136-05 — What the import command/endpoint imports

**Context.** The brief lists `access-codes:import` and `POST /api/v2/AccessCode::import`, and also settles that plaintext PINs are revealed once at creation and later exports contain metadata only. An export therefore cannot be re-imported as codes: it holds neither the PIN nor anything reversible (only bcrypt hashes and — if it were included — the HMAC lookup, which would allow offline brute force of a 6-digit PIN and must not be exported). So import needs its own contract.

**Option A (recommended): import creates new codes from a recipient CSV.**
- Idea: CSV with header `label,expires_at` (both optional per row); one code per row, generated by the same generator with `digits` (CLI option / request field, default 6), the 4-digit-above-500 guard counting rows, same dummy-password step on the first codes, all-or-nothing transaction; the response / CLI output lists the new plaintext PINs once; unknown columns or bad rows reject the whole file (422 / non-zero).
- Spec impact: FR-136-19, DO-136-08 (`import`), API-136-06, CLI-136-05; reuses `GenerateAccessCodes`.
- Pros: ✅ fits R5 (no secret in the input, PINs shown once); ✅ reuses the generator, guards and dummy password; ✅ good for onboarding a list of recipients in one call.
- Cons: ❌ new random PINs, not chosen by the operator; ❌ import cannot restore or migrate existing codes from another instance.

**Option B: import accepts admin-chosen PINs.**
- Idea: CSV with header `label,pin,expires_at`; each `pin` must be digits of the selected length, is hashed and looked up on import, never stored or logged in clear; duplicates within the album or malformed rows fail the whole file; response metadata only (the operator already has the PINs).
- Spec impact: same surfaces as A, with per-row validation and duplicate reporting; no plaintext `pin` in the response.
- Pros: ✅ lets operators pre-print or pre-assign PINs; ✅ can recreate a code whose plaintext the operator still holds.
- Cons: ❌ operators can pick weak, reused or patterned PINs; ❌ puts PINs in an uploaded CSV file (a leak path the generator avoids); ❌ needs per-row error reporting and dedup logic.

**Option C: import re-attaches metadata from a metadata-only export.**
- Idea: CSV identical to export (`id,album_id,label,expires_at,...`); updates `label` and `expires_at` of existing rows matched by id and album, creates nothing, takes no `digits`.
- Spec impact: FR-136-19; only an update path; export becomes the import format.
- Pros: ✅ symmetric with export; ✅ no secrets in the file; ✅ small.
- Cons: ❌ cannot bring codes into another album or instance; ❌ only meaningful after a database restore, narrow usefulness; ❌ rows that do not exist are skipped or rejected, which surprises operators expecting "import codes".

**Next action.** Owner to pick A, B or C; update FR-136-19, DO-136-07, API-136-06, CLI-136-05 and unblock T-136-17.

## Resolutions (implemented 2026-12-22, branch `pin-codes`)

The implementation settles four of the questions above. Their "Next action" lines
in the details sections are superseded by the outcomes below; the spec sections
they name still describe the intended behaviour and were written against them.

- **Q-136-01 → Option A.** One code row gates exactly the album it belongs to and
  nothing is inherited in either direction: `Unlock::do()` never propagates a PIN and
  `AlbumPolicy::isUnlocked()` re-validates only the code stored for that album.
- **Q-136-03 → Option A.** `VerifyPin::MAX_ATTEMPTS = 5`, `VerifyPin::DECAY_SECONDS = 900`,
  counted before verification, cleared on success. The limiter answers with the
  existing `UnauthorizedException` (403) rather than a dedicated 429.
- **Q-136-04 → Option B.** `AlbumAccessCode::recordUse()` runs on a successful unlock
  (`use_count`, `first_seen_at`, `last_seen_at`); `touchLastSeen()` refreshes
  `last_seen_at` during re-validation at most once every 5 minutes.
- **Q-136-05 → Option A, simplified.** The importer reads the first CSV column as the
  label and creates one code per row. Expiry is a single `--expires` / `expires_at`
  value for the whole import rather than a per-row column.
- **D14 (URL parameter path) → dedicated middleware.** The spec proposes an
  `allow_access_codes` flag on `Unlock::do()`. What shipped is a separate
  `App\Http\Middleware\UnlockWithAccessCode` that runs before `UnlockWithPassword` on
  the album page routes: it opens `?code=` links, and on an album that carries codes
  it drops a `?password=` parameter before the legacy middleware sees it.
  `UnlockWithPassword` itself is untouched, so its upstream unit test stays green.
