# Wind4Life — Candidate Submission Report

**Candidate:** Ashik
**Stack:** Laravel 11 · Sanctum · MySQL 8 · Redis · PHPUnit
**Exercise:** [Wind4Life Laravel backend](README.md)

---

## Table of Contents

1. [Requirements Fulfilled](#requirements-fulfilled)
2. [Part 1 — Export Feature](#part-1--export-feature)
3. [Part 2 — Issues Found and Fixed](#part-2--issues-found-and-fixed)
4. [Developer Tooling](#developer-tooling)
5. [Notes for the Follow-up Discussion](#notes-for-the-follow-up-discussion)

---

## Requirements Fulfilled

| Requirement | Status |
|---|---|
| Export endpoint supporting JSON format | Done |
| Export endpoint supporting CSV format | Done |
| Code changes with tests | Done — 9 test cases in `ExportTest.php` |
| Written report covering every issue found | Done — this document |
| What / Why / Fix for each issue | Done — all issues below |
| Notes for follow-up discussion | Done — final section |

---

## Part 1 — Export Feature

### What Was Built

A new endpoint `GET /api/readings/export` that exports wind speed readings in JSON or CSV format. It supports the same filtering parameters already available on the readings list, plus optional scoping to a single anemometer device.

### API Contract

```
GET /api/readings/export
  ?format=json          (default) | csv
  ?anemometer_id=       optional UUID — scope export to one device
  ?tags_any=            comma-separated tag names (OR match)
  ?tags_exact=          comma-separated tag names (exact set match)
```

**Authentication:** Required (Sanctum Bearer token). Returns `401` if unauthenticated.
**Validation:** `format` must be `json` or `csv`. Invalid values return `422` with a validation error message.

### Response Formats

| Format | Content-Type | Delivery |
|---|---|---|
| `json` | `application/json` | Inline JSON array `[{...}, {...}]` |
| `csv` | `text/csv; charset=UTF-8` | File download: `readings-export.csv` |

CSV columns: `id, speed, recorded_at, anemometer_id, anemometer_name, tags`

Tags within a CSV row are pipe-separated (e.g. `gusty|stormy`) so the file remains tabular — one row per reading.

### Implementation Decisions

**Location:** An `export()` method was added to the existing `ReadingController`, consistent with how all other reading actions are handled in the codebase. A dedicated `ExportController` would have been reasonable for a more complex feature but adds indirection without benefit at this scope.

**Route ordering:** `GET readings/export` is registered **before** `Route::apiResource('readings', ...)`. Laravel matches routes top-to-bottom — without this ordering, the `{reading}` wildcard captures the literal segment `export`, returning a 404 or triggering a model lookup failure.

**Streaming over buffering:** Both formats use `response()->stream()` / `response()->streamDownload()` with `chunkById(200)` rather than loading the full result set into a PHP Collection. Memory consumption is bounded at approximately 200 rows regardless of the total dataset size — important for a system that collects sensor data continuously over years.

**Reusing `ReadingFilter`:** The export passes `tags_any` and `tags_exact` through `ReadingFilter::apply()`, the same class used by the list endpoint. Both endpoints share identical tag-filtering semantics with no duplication.

**`anemometer_id` filter:** The list endpoint (`GET /api/readings`) intentionally omits an `anemometer_id` filter for parity with the Django original. The export endpoint adds it because the practical use case — "download all readings from device X" — is compelling, and the nested endpoint (`/anemometers/{id}/readings`) does not support export. This is a deliberate, scoped extension.

### Tests Written

File: `tests/Feature/Api/ExportTest.php` — 9 test cases:

| Test | What it covers |
|---|---|
| `test_export_requires_authentication` | Unauthenticated request → 401 |
| `test_export_json_returns_all_readings_as_json_array` | Response structure, field names, record count |
| `test_export_json_is_the_default_format` | Omitting `?format` defaults to JSON |
| `test_export_csv_returns_correct_content_type_and_disposition` | `Content-Type` and `Content-Disposition` headers |
| `test_export_csv_body_contains_header_row_and_data_rows` | CSV column headers and data row integrity |
| `test_export_csv_tags_column_is_pipe_separated` | Tag serialisation format within a CSV cell |
| `test_export_json_respects_tags_any_filter` | Tag filter integration |
| `test_export_json_respects_anemometer_id_filter` | Scoped export by device |
| `test_export_rejects_unknown_format` | `?format=xml` → 422 with validation error |

**Technical note:** Laravel's `TestResponse::getContent()` returns `false` for `StreamedResponse` objects — streamed content is never buffered by Symfony's response layer. All tests that read the response body use `$response->streamedContent()`, which wraps the streaming callback in output buffering to capture the content for assertion.

---

## Part 2 — Issues Found and Fixed

The following issues were identified in the codebase and fixed in this submission. Each entry covers what the issue is, why it matters, and the fix applied.

---

### 1. `recorded_at` is silently overridden on every Reading create

**Where:** `app/Models/Reading.php` — `booted()`, the `creating` hook.

```php
// Original — always discards caller-supplied value
static::creating(function (Reading $reading): void {
    $reading->recorded_at = now();
});
```

**Why it matters:** `StoreReadingRequest` marks `recorded_at` as `required` and validates it as a `date`. The client must supply a value for validation to pass — but that value is then silently discarded and replaced with the server clock. Every reading is always timestamped "now", regardless of what was sent. Historical imports, backdating, and any time-series replay are impossible.

**Fix applied:**

```php
static::creating(function (Reading $reading): void {
    if (empty($reading->recorded_at)) {
        $reading->recorded_at = now();
    }
});
```

A regression test (`test_recorded_at_is_persisted_from_request_not_overridden`) was added to `ReadingTest.php`.

---

### 2. `ReadingFilter::filterTagsExact` discards the caller's query constraints

**Where:** `app/Http/Filters/ReadingFilter.php` — `filterTagsExact()`.

```php
// Original — creates a brand-new builder, silently discarding all caller constraints
return Reading::query()->whereIn('id', $matchingIds);
```

**Why it matters:** Any constraints applied to the builder before calling `ReadingFilter::apply()` are silently dropped when `tags_exact` is used. Concretely: `GET /api/readings/export?tags_exact=gusty&anemometer_id=xxx` returns readings from **all** anemometers, not just device `xxx`. The `tags_any` branch does not have this bug — only `tags_exact`.

**Fix applied:** Candidate IDs are resolved using a separate independent query; then `whereIn` is applied to the **original** `$query`, preserving all caller constraints:

```php
$candidates = Reading::query()
    ->whereHas('tags', fn ($q) => $q->whereIn('name', $tags))
    ->distinct()->with('tags')->get();

// ... PHP set-equality filter to $matchingIds ...

return $query->whereIn('id', $matchingIds);  // original builder preserved
```

---

### 3. No rate limiting on the authentication endpoint

**Where:** `routes/api.php` — `Route::post('auth-token', ...)`.

**Why it matters:** With no throttle, an attacker can send unlimited password-guessing requests against `POST /api/auth-token` with no lockout or delay. A short wordlist can exhaust common passwords for any known username in seconds.

**Fix applied:**

```php
Route::middleware('throttle:10,1')->post('auth-token', AuthTokenController::class);
```

For production, a per-username throttle using Laravel's `RateLimiter` facade is stronger than per-IP alone, since distributed attacks rotate source IPs.

---

### 4. Every login mints a new token without revoking existing ones

**Where:** `app/Http/Controllers/Api/AuthTokenController.php`.

```php
// Original — no revocation before minting
$token = $user->createToken('api-token')->plainTextToken;
```

**Why it matters:** Each login appends a new row to `personal_access_tokens` without invalidating previous ones. Any exfiltrated token stays valid indefinitely. A user logging in daily accumulates 365 live tokens per year with no upper bound.

**Fix applied:**

```php
$user->tokens()->where('name', 'api-token')->delete();
$token = $user->createToken('api-token')->plainTextToken;
```

Revocation is scoped to the `api-token` name so tokens with other names (e.g. future mobile device tokens) are unaffected.

---

### 5. Tag names are not case-normalised — silent duplicate tags

**Where:** `app/Models/Tag.php` — `booted()` creating hook.

**Why it matters:** Without normalisation, submitting `"Gusty"` and `"gusty"` creates two distinct rows in the `tags` table. The `tags_any` / `tags_exact` filters compare by exact name, so filtering on `tags_any=gusty` silently misses all readings tagged `"Gusty"`. Tag data fragments over time.

**Fix applied:**

```php
static::creating(function (Tag $tag): void {
    if (! empty($tag->name)) {
        $tag->name = strtolower((string) $tag->name);
    }
    ...
});
```

A `TagModelTest` class (3 test cases) was added to `AnemometerModelTest.php` covering name lowercasing, mixed-case deduplication, and slug derivation.

---

### 6. `statefulApi()` causes HTML error pages instead of JSON 401

**Where:** `bootstrap/app.php` — `$middleware->statefulApi()`.

**Why it matters:** `statefulApi()` registers Sanctum's SPA cookie middleware, which treats `localhost` as a stateful domain. Any unauthenticated request from a local API client (Postman, curl) is handled as a web session request — the Authenticate middleware attempts to redirect to `route('login')`, which does not exist, producing a `RouteNotFoundException` rendered as an **HTML error page**. Developers receive HTML instead of a JSON `401`, making the API appear broken.

**Fix applied:**

```php
->withMiddleware(function (Middleware $middleware) {
    // statefulApi() removed — pure Bearer-token API, no SPA cookie session needed
})
->withExceptions(function (Exceptions $exceptions) {
    $exceptions->shouldRenderJsonWhen(
        fn ($request) => $request->is('api/*') || $request->expectsJson()
    );
})
```

---

### 7. Dead unreachable code in `UserController::index`

**Where:** `app/Http/Controllers/Api/UserController.php` — `index()`.

```php
->unless($authUser, fn ($q) => $q->whereRaw('1 = 0'))  // never executes
```

**Why it matters:** Behind `auth:sanctum`, `$request->user()` is guaranteed non-null. The `unless` branch (`WHERE 1=0`) can never execute. Dead conditional logic on an authentication check signals uncertainty about middleware guarantees and misleads future maintainers.

**Fix applied:** Dead branch removed. Simplified to `->whereKey($authUser->getKey())`.

---

### 8. Route parameter names mismatch route segments in `AnemometerReadingController`

**Where:** `app/Http/Controllers/Api/AnemometerReadingController.php` — `index()` and `show()`.

Route: `anemometers/{anemometer}/readings/{reading}`
Original: `index(Request $request, string $anemometerId)`, `show(string $anemometerId, string $readingId)`

**Why it matters:** Laravel resolves route parameters **by name**. `{anemometer}` binds to a `$anemometer` parameter. The misnamed `$anemometerId` happened to receive the value by positional coincidence. Adding implicit model binding or injecting a service dependency before the ID parameter would silently break resolution with no error message.

**Fix applied:** All parameter names renamed to match their route segment names exactly (`$anemometer`, `$reading`).

---

### 9. Auto-generated files committed to version control

**Where:** `.gitignore`.

**Why it matters:** The `.gitignore` was missing entries for `storage/framework/views/` and `storage/logs/`. This causes 20+ Blade cache files and the `laravel.log` (which may contain stack traces, SQL queries, and internal path names) to appear as unstaged changes on every developer's machine. A careless `git add .` commits sensitive, machine-generated content permanently into git history.

**Fix applied:**

```gitignore
/storage/framework/views/
/storage/logs/
```

---

### 10. Shared static counter in `AnemometerFactory` — brittle across test runs

**Where:** `database/factories/AnemometerFactory.php`.

```php
protected static int $sequence = 0;
```

**Why it matters:** Static properties persist across all test cases in the same PHP process. The counter increments globally — if tests are reordered or run in parallel (e.g. Paratest), anemometer names shift unpredictably. Any test asserting on a sequential name would break silently.

**Fix applied:** Replaced with a faker-based unique random name that is collision-free across all test runs without shared state:

```php
'name' => 'Anemometer-' . $this->faker->unique()->lexify('????????'),
```

---

### 11. Redundant local scope duplicates the global ordering scope on `Reading`

**Where:** `app/Models/Reading.php` — `scopeOrderByRecorded()`.

**Why it matters:** The global scope unconditionally applies `ORDER BY recorded_at DESC` to every `Reading` query. The local scope `scopeOrderByRecorded()` applies the same ordering on demand. Calling `->orderByRecorded()` produces two `ORDER BY` clauses on the same column — redundant and potentially confusing to future maintainers.

**Fix applied:** `scopeOrderByRecorded()` removed. For ascending order, callers use `->withoutGlobalScope('orderByRecordedAtDesc')->orderBy('recorded_at', 'asc')`.

---

## Summary of All Fixes

| # | File Modified | What Was Fixed |
|---|---|---|
| 1 | `app/Models/Reading.php` | `recorded_at` override — now respects caller-supplied value |
| 2 | `app/Http/Filters/ReadingFilter.php` | `filterTagsExact` preserves original builder constraints |
| 3 | `routes/api.php` | `throttle:10,1` added to `POST /api/auth-token` |
| 4 | `app/Http/Controllers/Api/AuthTokenController.php` | Old tokens revoked before minting a new one |
| 5 | `app/Http/Controllers/Api/UserController.php` | Dead `unless()` branch removed from `index()` |
| 6 | `app/Models/Tag.php` | Tag names normalised to lowercase on create |
| 7 | `bootstrap/app.php` | `statefulApi()` removed; JSON exception handler added |
| 8 | `app/Http/Controllers/Api/AnemometerReadingController.php` | Route parameter names corrected |
| 9 | `.gitignore` | `storage/framework/views/` and `storage/logs/` added |
| 10 | `database/factories/AnemometerFactory.php` | Static `$sequence` replaced with faker unique name |
| 11 | `app/Models/Reading.php` | Redundant `scopeOrderByRecorded()` removed |
| — | `app/Http/Controllers/Api/ReadingController.php` | New `export()`, `streamJson()`, `streamCsv()` methods (Part 1) |
| — | `routes/api.php` | Export route registered before `apiResource` |

**Regression tests added:**
- `test_recorded_at_is_persisted_from_request_not_overridden` — `ReadingTest.php`
- `TagModelTest` (3 test cases) — `AnemometerModelTest.php`
- `ExportTest.php` — 9 test cases covering the new export endpoint

---

## Developer Tooling

### Postman Collection

A fully updated Postman collection (`Anemometer API.postman_collection.json`) is included in the repository root. It covers every endpoint in the API and is ready to use out of the box:

- **`{{baseUrl}}` collection variable** — set once, applies to all requests. Default: `http://localhost:8000`.
- **Auto-token pre-request script** — the "Generate Auth Token" request automatically saves the returned token to a `{{token}}` collection variable. All subsequent requests use it via `Authorization: Bearer {{token}}` — no manual copy-paste required.
- **All endpoints covered:** Authentication, Anemometers (full CRUD), Nested Readings, Readings (full CRUD), Export (JSON, CSV, with filters), Users.
- **Export requests:** Includes four ready-to-use export examples — JSON (all), CSV (all), CSV scoped to one anemometer, and JSON filtered by tags.
- **Tag filter examples:** Dedicated requests for `?tags_any=` (OR match) and `?tags_exact=` (exact set match) on the readings list.

### phpMyAdmin

A `phpmyadmin` service was added to `docker-compose.yml` to provide a visual database browser during development:

```yaml
phpmyadmin:
  image: 'phpmyadmin:latest'
  ports:
    - '8081:80'
  environment:
    PMA_HOST: mysql
    PMA_USER: '${DB_USERNAME:-sail}'
    PMA_PASSWORD: '${DB_PASSWORD:-password}'
  networks:
    - sail
  depends_on:
    - mysql
```

Access at `http://localhost:8081` after `sail up`. Credentials are read from `.env` (defaults: `sail` / `password`). This makes it straightforward to inspect tables, verify migrations, and validate seed data without needing a separate database client.

---

## Notes for the Follow-up Discussion

**On ownership and multi-tenancy.** The application has users and devices but no link between them. Before adding real users, the team needs to decide: is ownership one-user-per-device, or can organisations share devices across accounts? This determines whether the schema needs a single `created_by` foreign key or a join table — and it drives the entire Policy layer design.

**On the export endpoint's memory model.** The current implementation streams chunks of 200 rows using `chunkById()`. For very large exports (millions of rows) the HTTP response stays open for a long time. A better pattern at scale is an asynchronous export job: the client `POST`s a job, receives a job ID, polls for completion, then downloads a pre-signed URL from object storage. The streaming approach here is pragmatic for the current data volume.

**On Redis and caching.** Redis is in the stack but nothing uses it. The `recentReadings` endpoint computes two correlated subquery averages per anemometer per request — identical work for all concurrent clients. A 60-second cache keyed on `(page, timestamp_window)` would absorb most of the concurrent read load with minimal code.

**On API versioning.** There is no version prefix on any route. Adding `/api/v1/` while the API is small costs almost nothing. Retrofitting it after external clients (sensor devices) exist is painful, especially for a non-profit that cannot force-upgrade hardware in the field.

**On soft deletes.** Deleting an anemometer currently hard-deletes it and cascades to all its readings at the database level. For an organisation whose primary asset is historical sensor data, this is a significant risk. Adding `SoftDeletes` to both `Anemometer` and `Reading` is low-effort insurance against accidental data loss and enables a basic audit trail.
