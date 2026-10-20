# Internal documentation

## Stack

PHP 8.5 · Laravel 13.31 · PHPUnit 12.5 · PostgreSQL 17 (Docker) · Composer 2.10

Laravel's default PHPUnit setup is used as-is (no Pest). Tests run against in-memory SQLite; the
Postgres container is only needed by the running app.

## Migration from Kotlin/Spring (2026-09-15)

The project began as a Spring Modulith application in Kotlin and was migrated to Laravel because
Spring was disproportionate to the scope and the author is more fluent in PHP. Practically no
logic was lost — the Kotlin codebase was 15 files containing two Steam API calls and a hand-rolled
OpenID 2.0 login.

| Kotlin | PHP | Note |
|---|---|---|
| `SteamLibraryService` + `SteamPlayerService` | `App\Services\Steam\SteamClient` | Merged: both hit the same API with the same auth and error handling. |
| `SteamOpenIdService` | `App\Services\Steam\SteamOpenId` | |
| `SteamGame` / `SteamPlayer` data classes | same names, `readonly class` + `fromApi()` | |
| `SteamAuthController` | `App\Http\Controllers\SteamAuthController` | |
| `SecurityConfig` + `SteamAuthentication` | `App\Http\Middleware\RequireSteamAuth` + a session key | |
| `HomeController` | — | Smoke endpoint, removed on 2026-09-18 in favour of `/api/me`. |
| `SteamLibraryPort` / `SteamOpenIdPort` / `SteamPlayerPort` | — | Dropped. Each had one implementation; `Http::fake()` covers the tests without them. Extract an interface when a second provider actually exists. |
| `ModuleStructureTests` (Spring Modulith) | — | No equivalent. Module boundaries are now convention, not enforced. |

Deliberately **not** carried over or added: a custom auth guard and any recommendation logic. The
data model is specified in `superpowers/specs/2026-09-12-data-storage-design.md`; its `users` and
`owned_games` part is implemented (see "Login and library sync").

## The dotted-query-parameter hack

PHP rewrites dots in query parameter names to underscores, so `$request->query()` turns Steam's
`openid.claimed_id` into `openid_claimed_id`. Steam's `check_authentication` verification requires
the parameters echoed back under their original names, so `SteamAuthController::openIdParams()`
parses the raw `QUERY_STRING` by hand instead of using the request's parsed bag. This is covered by
`SteamAuthFlowTest::test_successful_callback_stores_steam_id_in_session`, which fails without it.

## Known fragilities

**Steam's login is OpenID 2.0, not OIDC.** The spec has been deprecated since 2014 and Steam is one
of the last large providers still running it. There is no fallback: if Steam retires the endpoint,
nobody can sign in. Accepted risk — a Steam-library product has no meaningful alternative identity
source.

**Verification requires a second round trip mid-callback.** Confirming the signature means posting
back to `steamcommunity.com/openid/login` while the user waits. If that call fails, `verify()`
returns `null` and the login is denied. This fails *closed*, which is the correct direction — a
transport failure must never be read as a valid signature — and is asserted by
`SteamOpenIdTest::test_it_fails_closed_when_steam_is_unreachable`.

**The Steam API key was committed to git history.** It lived in
`src/main/resources/application.properties` in the Kotlin tree. Deleting the file does not remove
it from history, so the key must be revoked at https://steamcommunity.com/dev/apikey and replaced.
The new key lives only in `.env`.

## Login and library sync

Spec: `superpowers/specs/2026-09-18-ui-auth-sync-design.md`.

**Topology.** The React app runs on Vite (`:5173`) and proxies `/api` and `/auth` to Laravel
(`:8000`) without rewriting `Host`, so the browser sees one origin: the Laravel session cookie just
works and there is no CORS. `SteamOpenId` builds `openid.realm` from the request (`url('/')`), not
`APP_URL`; otherwise `return_to` (on `:5173`) would fall outside the realm and Steam would refuse.

**Flow.** `/auth/steam` redirects to Steam. The callback verifies the signature, regenerates the
session, stores `steam_id`, runs `LibrarySync::run()` and redirects to `FRONTEND_URL/profile`
(`FRONTEND_URL/?login=failed` if verification fails). There is no Laravel auth guard: the session
key is the login, and `RequireSteamAuth` returns `401 {"error":"unauthenticated"}` for `api/*`.

**Tables.**

```mermaid
erDiagram
    users ||--o{ owned_games : owns
    games |o..o{ owned_games : "left join only"

    users {
        string steam_id PK
        string persona_name "falls back to steam_id"
        timestamp library_synced_at "NULL = never synced"
        boolean library_private "private profile, not an empty library"
    }
    owned_games {
        string steam_id PK,FK
        integer app_id PK "no FK: user may own undiscovered games"
        string name "denormalized; catalog name wins when known"
        integer playtime_minutes
        timestamp first_seen_at "insert-only, survives every resync"
        timestamp last_seen_at "not advanced = no longer owned"
    }
    games {
        integer app_id PK
        json tags
    }
```

`owned_games.app_id` has **no** foreign key on purpose: users own games the crawl has not
discovered yet, and an FK would fail the sync or silently drop rows. Do not "fix" this.

**Sync.** `LibrarySync` upserts the `users` row from `GetPlayerSummaries` and sets `last_login_at`,
always inline, because `/api/me` reads it immediately. The library fetch is the slow part, so
`LibraryFreshness` decides whether the user waits for it:

```mermaid
stateDiagram-v2
    [*] --> Classify: login callback
    Classify --> FRESH: synced within resync_days
    Classify --> NEVER: library_synced_at IS NULL
    Classify --> STALE: older than resync_days
    Classify --> FORCE_INLINE: older than max_stale_days

    FRESH --> [*]: no Steam call
    NEVER --> Inline
    FORCE_INLINE --> Inline
    STALE --> Deferred

    Inline: sync before the response
    Deferred: defer(), after the response flushes
    Inline --> [*]
    Deferred --> [*]
```

`FORCE_INLINE` is insurance, not an optimization. `defer()` runs in the same PHP process after the
response is flushed, and PHP-FPM may kill the worker first, silently and with no error. Without the
ceiling, a user whose `defer()` never fires would stay on a stale library forever. With it, the
worst case is waiting once every `max_stale_days`.

The deferred closure takes the `User` it closes over and touches no request or session state: both
are already gone when it fires. Under PHPUnit `defer()` runs inline, so breaking that rule would
pass the suite and fail only in production.

```mermaid
sequenceDiagram
    participant C as SteamAuthController
    participant S as LibrarySync
    participant API as Steam Web API
    participant DB as Postgres

    C->>S: run(steamId)
    S->>API: GetPlayerSummaries
    S->>DB: upsert users, last_login_at
    Note over S: LibraryFreshness decides
    S->>API: GetOwnedGames
    API-->>S: SteamLibrary or UpstreamUnavailable

    alt truncated or unavailable
        S->>S: log, return
        Note over DB: library_synced_at untouched,<br/>next login retries
    else answered
        S->>DB: BEGIN
        S->>DB: upsert owned_games (chunks of 1000)
        S->>DB: library_synced_at = now(), library_private
        S->>DB: COMMIT
    end
```

`first_seen_at` is insert-only (excluded from the update columns of the upsert), so a resync updates
playtime without destroying the signal behind "you picked this up recently". Rows missing from a
later sync are never deleted: a stale `last_seen_at` is almost always an API hiccup, not a refund.
`library_synced_at` is the **last** write inside the transaction, because stamping it before the
upsert would let a crash leave a fresh timestamp over a partial library, stranding that user for a
whole window with nothing to retry it.

Chunks of 1000 rows because Postgres caps a statement at 65535 bound parameters, and seven columns
times a 10k-game library would exceed it. Every chunk shares the one transaction.

**Truncated responses.** Steam answers 200 with a partial list under load. A response carrying less
than `config('library.min_retained')` (0.5) of the stored row count is rejected whole. The
threshold is loose because refunds, family-share expiry and region changes do genuinely shrink
libraries. A first sync has nothing to compare against, so any count is accepted, and a private
profile is exempt because no games is the correct answer there.

**Failure modes.** `getOwnedGames()` returns a `SteamLibrary` (games plus a `private` flag) or
throws `UpstreamUnavailable`. Four outcomes that must never collapse into one:

| Steam answered | Stored | `library_synced_at` |
|---|---|---|
| games | upserted | stamped |
| `response: {}` (private) | old rows kept | stamped, `library_private = true` |
| far fewer games than stored | nothing | untouched, retried next login |
| non-2xx or transport error | nothing | untouched, retried next login |

- Player summary failed on first login: user created with `persona_name = steam_id`.
- `UpstreamUnavailable` is caught and logged at warning (expected); anything else logs at error
  (unexpected). Neither escapes, so the callback never 500s.

**Catalog join.** `/api/me` left-joins `owned_games` to the catalog `games` table for tags and
review stats. The join is left, not inner, because a user owns games the crawl has not discovered
yet; those fall back to `owned_games.name`.

## Upstream failure is never data (fixed 2026-10-19)

`SteamClient::get()` throws `App\Services\UpstreamUnavailable` on any transport error or non-2xx
status, matching `SteamStore` and `SteamSpyClient`. **Only a 200 response is an answer**: an outage,
a timeout and a revoked API key can no longer be read as "this user owns nothing", which would have
let the coming library-sync overwrite a real library with an empty set.

Degrading is now opt-in per caller rather than the default:

| Caller | On `UpstreamUnavailable` | Why |
|---|---|---|
| `getOwnedGames()` | propagates | The write path must skip the update, not persist an empty library. |
| `getPlayerSummary()` | catches, returns `null` | Display only; a missing persona name costs nothing. |
| `getAppList()` | catches, returns `null` | `catalog:discover` reads `null` as "stop this run"; its cursor survives in `crawl_state`. |
| `LibrarySync` | catches, logs, skips the write | The snapshot survives and `library_synced_at` stays stale, so the next login retries. |

A private profile and a genuinely empty library are both "no games", so `getOwnedGames()` returns a
`SteamLibrary` that carries the reason rather than a bare array. Steam gives one signal: a private
profile answers `{"response":{}}` while an empty public library still carries `game_count`.

This supersedes the `array|string|null` union with a `PRIVATE` string sentinel that
`docs/superpowers/specs/2026-09-18-ui-auth-sync-design.md` specified. Same three outcomes, but the
union pushed the distinction into every caller, while the result object and the exception keep it in
one place.

Asserted by `SteamClientTest::test_steam_outage_throws_instead_of_reporting_an_empty_library`,
`test_transport_failure_throws`, `test_rejected_api_key_throws`,
`test_private_profile_is_flagged_private` and `test_empty_public_library_is_not_private`.

## pgvector

`compose.yaml` runs `pgvector/pgvector:pg17` rather than `postgres:17`, because the official image
does not ship the extension. `2026_10_19_000000_enable_pgvector.php` runs
`CREATE EXTENSION IF NOT EXISTS vector`, guarded to the `pgsql` driver so the SQLite test suite
still migrates. Nothing declares a `vector` column yet; the extension lands first so the migration
that does cannot fail on a fresh database.

If a later migration fails with `could not open extension control file ".../vector.control"`, the
database is running the plain `postgres` image. Switching the image is not enough on an existing
volume — the extension installs per database, so re-run `php artisan migrate`.

Covered by `PgvectorExtensionTest`, which uses `pretend()` to capture the SQL for both drivers
without connecting to either.

## Configuration

Steam endpoints are read from `config/services.php` (`services.steam.api_url`, `login_url`, `media_url`,
`capsule_url`), overridable via `STEAM_API_URL`, `STEAM_LOGIN_URL`, `STEAM_MEDIA_URL`, `STEAM_CAPSULE_URL`.
`FRONTEND_URL` (`config('app.frontend_url')`) is where the login callback sends the browser. Container-built services
(`SteamClient`, `SteamOpenId`) receive them via `#[Config]` constructor injection; the static
`SteamGame::fromApi` factory calls `config()` inline since the container never builds it. Protocol constants (OpenID 2.0
namespace URIs, the `claimed_id` pattern) stay in code: they are part of the spec, not deployment settings.

## Catalog crawl

Three scheduled artisan commands fill the `games` table (`routes/console.php`). Production needs one
cron entry, `* * * * * cd /app && php artisan schedule:run`; locally, run `php artisan schedule:work`.

| Command | Schedule | Source | Fills |
|---|---|---|---|
| `catalog:discover` | daily | `IStoreService/GetAppList` (needs `STEAM_API_KEY`) | `app_id`, `name` |
| `catalog:fetch-details` | every minute, 40 apps | Steam store `appdetails` (keyless) | description, release date, developer, publisher, price |
| `catalog:fetch-stats` | every minute, 50 apps | SteamSpy, or Steam as fallback | `tags`, `review_count`, `positive_ratio` |

Rate limits (observed, not documented): the Steam store allows about 200 requests per 5 minutes per IP;
SteamSpy about 1 request per second, which `fetch-stats` enforces with a sleep. Batch sizes live in
`config/catalog.php`. The first full crawl of ~120k games takes about 2-3 days.

**Resumability.** Progress lives in each row (`*_fetched_at`, `*_attempts`), not in the job. Any crash or
outage just leaves rows in the queue for the next run. Discovery keeps a page cursor in `crawl_state` and
only advances its `last_modified_since` watermark after a full sweep, so a crash never skips apps.

**Failures.** Attempts are incremented before each HTTP call, so an app that crashes the process is still
retired after `max_attempts` (3). An upstream outage (transport error, 429, 5xx) is different: it throws
`UpstreamUnavailable`, refunds the attempt and stops the batch, so rate limiting never retires games.
Apps a source has no data for (delisted, unknown to SteamSpy) record `*_error` and burn an attempt.

**SteamSpy fallback.** SteamSpy is a third-party service with no uptime guarantee. If it dies, set
`CATALOG_STATS_SOURCE=steam`: stats then come from Steam genres (coarse) plus `appreviews`. The queue is
the same rows, so the crawl continues where SteamSpy stopped. The fallback never overwrites
SteamSpy-filled rows. Switching back to `steamspy` re-queues every row with `stats_source = 'steam'` to
upgrade its tags. While on the fallback, `fetch-details` halves its batch because both share the store limit.
