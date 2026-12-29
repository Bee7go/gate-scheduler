# API Documentation

> **Interactive docs:** the app serves try-it-enabled documentation at `/docs/api`,
> generated from the code as an [OpenAPI 3.1 document](openapi.json).

## Base URL

All endpoints are prefixed with:

```
/api/v1
```

---

## Versioning

The API is versioned through the URL path. `v1` is the current and only version.

**What `v1` guarantees.** Within `v1`, existing endpoints, request parameters, response fields, status codes, and authentication semantics do not change in ways that break a correctly written client. The following are considered **non-breaking** and may happen within `v1` at any time — clients must tolerate them:

- New endpoints
- New optional request parameters
- New fields in response bodies (ignore fields you don't recognize)
- New values in free-form text fields (e.g. log or reason strings)
- New values in enumerated status fields (e.g. gate status, sync run status) — treat an unrecognized value as "unknown" rather than failing

**What counts as breaking** — and therefore only ships as a new `/api/v2` prefix:

- Removing or renaming an endpoint, parameter, or response field
- Changing a field's type or meaning, or a response's status code
- Tightening validation on an existing parameter
- Changing authentication or rate-limiting semantics in a way that rejects previously valid requests

**Deprecation process.** If an endpoint or field is scheduled for removal in a future version, it is announced in the [changelog](../CHANGELOG.md), and the old behavior keeps working for the entire remaining life of its version. A new major version runs alongside the previous one for a minimum of 6 months before the old version is retired.

Releases are tracked in the [changelog](../CHANGELOG.md) following [Semantic Versioning](https://semver.org/): the major version bumps only with a new API version prefix.

---

## Authentication

The API uses two layers of authentication:

| Layer | How to get it | Where to send it | Used for |
|-------|--------------|-------------------|----------|
| **Bearer token** | `POST /login` | `Authorization: Bearer <token>` | Account actions (creating API keys) |
| **API key** | `POST /api-keys` (requires Bearer) | `X-Api-Key: <key>` | Data endpoints (allocations, gates, etc.) |

**Bearer tokens** expire after 1 hour. **API keys** expire after 1 year.

Both are shown only once when created — store them safely.

### Scopes

Every API key declares its scopes at creation (`POST /api-keys` with
`"scopes": ["read"]`) — the field is required, so a key's access is always an
explicit choice. Keys issued before scopes existed were migrated with all
three scopes, keeping their access unchanged.

| Scope | Grants |
|-------|--------|
| `read` | All GET data endpoints (allocations, gate status, unavailabilities, statistics, system health/status) |
| `write` | `POST /gates/unavailabilities`, `DELETE /gates/unavailabilities/{id}` |
| `sync` | `POST /system/sync-now` |

A request outside the key's scopes gets `403` with
`{"code": "insufficient_scope", "message": "This API key is missing the required scope [write]."}`.

### Rate limits

Every data endpoint is rate limited **per API key** — 60 requests/minute by
default (`API_KEY_RATE_LIMIT_PER_MINUTE`), or the key's own
`rate_limit_per_minute` when set by the operator (there is deliberately no
API for a client to change its own limit). Responses carry `X-RateLimit-Limit`
and `X-RateLimit-Remaining`; exceeding the limit returns `429` with a
`Retry-After` header. The key-management endpoints (`/api-keys`) are limited
**per user** — 30 requests/minute by default
(`BEARER_RATE_LIMIT_PER_MINUTE`). The authentication endpoints are limited by IP
(10/minute) and `POST /system/sync-now` additionally to 1 request per
2 minutes per key.

### Idempotency

`POST /api-keys` and `POST /gates/unavailabilities` honor an optional
`Idempotency-Key` header (1–255 characters: letters, digits, dashes,
underscores). Retrying the same request with the same key within 24 hours
replays the original response — marked with an `Idempotency-Replayed: true`
header — instead of repeating the action. Reusing a key with a *different*
request returns `409`, as does retrying while the first attempt is still in
progress (that `409` carries a `Retry-After` header). A malformed header
value is rejected with `422`. Definitive responses (including `4xx`) are
recorded and replayed; `5xx` responses are not, so a genuine server error can
be retried. An attempt whose process died mid-request releases the key after
60 seconds — note that the outcome of such an abandoned attempt is unknown,
so check whether the resource exists before retrying a create. Keys are
scoped per credential, and recorded responses are encrypted at rest and
pruned after the 24-hour window.

### Request IDs

Every response carries an `X-Request-Id` header, which also appears in the
server logs for that request — include it when reporting a problem. You may
supply your own (up to 64 characters: letters, digits, dashes, underscores)
and it will be echoed back; malformed values are replaced with a generated
UUID.

---

## Quick Start

1. **Register** an account → `POST /register`
2. **Log in** to get a Bearer token → `POST /login`
3. **Create an API key** using your Bearer token → `POST /api-keys`
4. **Use the API key** for all data requests via the `X-Api-Key` header

---

## Endpoints Overview

### Authentication (no auth required)

| Method | Endpoint | Description |
|--------|----------|-------------|
| `POST` | `/register` | Create a new user account |
| `POST` | `/login` | Log in and receive a Bearer token |

### Account Management (Bearer token required)

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/api-keys` | List your API keys |
| `POST` | `/api-keys` | Generate a new API key |
| `DELETE` | `/api-keys/{apiKey}` | Revoke one of your API keys |

### Data (API key required)

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/allocations` | List flight-to-gate allocations (paginated, filterable) |
| `GET` | `/gates/status` | See which gates are free, occupied, or under maintenance |
| `GET` | `/gates/unavailabilities` | List gate unavailability windows |
| `POST` | `/gates/unavailabilities` | Create a new gate unavailability |
| `DELETE` | `/gates/unavailabilities/{id}` | Delete a gate unavailability |
| `GET` | `/statistics` | Period-scoped statistics for dashboards |

### System (API key required)

| Method | Endpoint | Description |
|--------|----------|-------------|
| `POST` | `/system/sync-now` | Trigger a flight sync on demand (rate limited) |
| `GET` | `/system/health` | Lightweight health check for the scheduler |
| `GET` | `/system/status` | Sync and OpenSky operational status |

---

## Error Responses

Every error the API defines carries a machine-readable `code` and a
human-readable `message`; only `422` responses additionally carry the
per-field `errors` map. Branch on `code` — it is part of the contract and
never changes meaning — not on `message`, whose wording may be refined at any
time. Two framework-level responses fall outside the catalog and carry
`message` only: a plain `500 Server Error` and the `503` served while the app
is in maintenance mode. (`GET /system/health` may also answer `503` with a
status report body — that is a health signal, not an error in this format.)

### `401 Unauthorized`

Returned when authentication is missing or invalid.

```json
{
  "code": "authentication_failed",
  "message": "Invalid API key."
}
```

### `422 Unprocessable Entity`

Returned when request validation fails. The `message` is always the same
stable summary; each field that failed validation is listed in `errors` with
its messages.

```json
{
  "code": "validation_failed",
  "message": "The request failed validation.",
  "errors": {
    "gate_id": ["The gate id field is required."],
    "start_at": ["The start at field is required."],
    "end_at": ["The end at field is required."]
  }
}
```

### Error codes

| Code | Status | When |
|------|--------|------|
| `validation_failed` | 422 | A request parameter or the `Idempotency-Key` header failed validation; see `errors`. |
| `authentication_failed` | 401 | API key or Bearer token missing, invalid, or expired. |
| `insufficient_scope` | 403 | The API key does not carry the scope the endpoint requires. |
| `not_found` | 404 | The route or resource does not exist; the message names what was missed. |
| `method_not_allowed` | 405 | The HTTP method is not supported on this route; the `Allow` header lists the supported ones. |
| `idempotency_conflict` | 409 | The `Idempotency-Key` was already used with a different request. |
| `idempotency_in_progress` | 409 | A request with this `Idempotency-Key` is still being processed; retry shortly. |
| `sync_in_progress` | 409 | Another flight sync is already running. |
| `rate_limited` | 429 | The rate limit was exceeded; see `Retry-After`. |
| `service_unavailable` | 503 | The credential store is unreachable; authentication fails closed. |

New codes may be added in minor releases; existing codes never change meaning
or disappear within `v1`.

---

## Endpoint Reference

### `POST /register`

Create a new account. No authentication needed. Rate limited to **10 requests per minute** per IP.

Operators can disable self-registration (`REGISTRATION_ENABLED=false`, recommended in production); the endpoint then returns `404`, and accounts are created with `php artisan app:create-user` instead.

#### Request Body

| Field | Type | Required | Rules |
|-------|------|----------|-------|
| `name` | string | yes | Max 255 characters |
| `email` | string | yes | Valid email, unique, max 255 characters |
| `password` | string | yes | Min 8 characters, must contain letters and numbers |
| `password_confirmation` | string | yes | Must match `password` |

#### Example

```bash
curl -X POST https://your-app.test/api/v1/register \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Jane Doe",
    "email": "jane@example.com",
    "password": "secret1234",
    "password_confirmation": "secret1234"
  }'
```

#### Response (`201 Created`)

```json
{
  "data": {
    "id": 1,
    "name": "Jane Doe",
    "email": "jane@example.com",
    "created_at": "2026-04-30T12:00:00.000000Z"
  }
}
```

---

### `POST /login`

Log in and receive a Bearer token (valid for 1 hour). No authentication needed. Rate limited to **10 requests per minute** per IP.

#### Request Body

| Field | Type | Required |
|-------|------|----------|
| `email` | string | yes |
| `password` | string | yes |

#### Example

```bash
curl -X POST https://your-app.test/api/v1/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "jane@example.com",
    "password": "secret1234"
  }'
```

#### Response (`200 OK`)

```json
{
  "data": {
    "token_type": "Bearer",
    "access_token": "your-access-token-here",
    "expires_in": 3600,
    "user": {
      "id": 1,
      "name": "Jane Doe",
      "email": "jane@example.com"
    }
  }
}
```

> Save the `access_token` — you'll need it to create API keys.

#### Response (`401 Unauthorized`) — wrong credentials

```json
{
  "code": "authentication_failed",
  "message": "Invalid credentials."
}
```

---

### `POST /api-keys`

Generate an API key (valid for 1 year). Requires a **Bearer token**.

#### Request Body

| Field | Type | Required | Rules |
|-------|------|----------|-------|
| `name` | string | yes | Max 255 characters |
| `description` | string | no | Max 255 characters |
| `scopes` | string[] | yes | At least one of `read`, `write`, `sync` |

Supports the optional [`Idempotency-Key` header](#idempotency).

#### Example

```bash
curl -X POST https://your-app.test/api/v1/api-keys \
  -H "Authorization: Bearer your-access-token-here" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "My App Key",
    "description": "Key for production use",
    "scopes": ["read", "write"]
  }'
```

#### Response (`201 Created`)

```json
{
  "data": {
    "id": 1,
    "name": "My App Key",
    "token_type": "ApiKey",
    "api_key": "your-new-api-key-here",
    "scopes": ["read", "write"],
    "created_at": "2026-04-30T12:00:00.000000Z",
    "expires_at": "2027-04-30T12:00:00.000000Z"
  }
}
```

> Save the `api_key` — it's only shown once. Use it via the `X-Api-Key` header for all data endpoints below.

---

### `GET /api-keys`

List API-key metadata for the authenticated user. Requires a **Bearer token**. The API key secret and its hash are never returned.

#### Query Parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `per_page` | integer | no | Results per page (1–100, default 15) |
| `page` | integer | no | Page number |

#### Response (`200 OK`)

```json
{
  "data": [
    {
      "id": 1,
      "name": "My App Key",
      "description": "Key for production use",
      "scopes": ["read", "write"],
      "rate_limit_per_minute": null,
      "last_used_at": "2026-04-30T12:00:00.000000Z",
      "expires_at": "2027-04-30T12:00:00.000000Z",
      "created_at": "2026-04-30T12:00:00.000000Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 15,
    "last_page": 1,
    "total": 1
  }
}
```

---

### `DELETE /api-keys/{apiKey}`

Revoke an API key owned by the authenticated user. Requires a **Bearer token**.

#### Response (`204 No Content`)

The API key is deleted and can no longer authenticate requests immediately.

#### Response (`404 Not Found`)

Returned when the key does not exist or does not belong to the authenticated user.

```json
{
  "code": "not_found",
  "message": "API key not found."
}
```

---

### `GET /allocations`

List flight-to-gate allocations. Paginated and filterable. Requires an **API key** with the `read` scope.

#### Query Parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `gate_code` | string | no | Filter by gate code (e.g. `A1`) |
| `occupied_from` | datetime | no | Only allocations starting at or after this date |
| `occupied_until` | datetime | no | Only allocations ending at or before this date |
| `per_page` | integer | no | Results per page (1–100, default 15) |
| `page` | integer | no | Page number |

#### Example

```bash
curl "https://your-app.test/api/v1/allocations?gate_code=A1&per_page=2" \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": [
    {
      "id": 1,
      "gate_id": 1,
      "flight_id": 7,
      "occupied_from": "2026-04-30T10:00:00.000000Z",
      "occupied_until": "2026-04-30T11:30:00.000000Z",
      "created_at": "2026-04-30T10:00:02.000000Z",
      "updated_at": "2026-04-30T10:00:02.000000Z",
      "gate": {
        "id": 1,
        "code": "A1",
        "created_at": "2026-04-01T08:00:00.000000Z",
        "updated_at": "2026-04-01T08:00:00.000000Z"
      },
      "flight": {
        "id": 7,
        "icao24": "3c4b26",
        "airport_icao": "EHAM",
        "direction": "arrival",
        "first_seen_at": "2026-04-30T09:45:00.000000Z",
        "last_seen_at": "2026-04-30T10:00:00.000000Z",
        "created_at": "2026-04-30T10:00:01.000000Z",
        "updated_at": "2026-04-30T10:00:01.000000Z"
      }
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 2,
    "last_page": 5,
    "total": 10
  }
}
```

---

### `GET /gates/status`

See the status of every gate at a specific point in time. Requires an **API key** with the `read` scope.

Each gate returns one of three statuses:
- **free** — no flight, no maintenance
- **occupied** — a flight is assigned
- **maintenance** — an unavailability window is active

#### Query Parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `at` | datetime | no | Point in time to check (default: now) |
| `gate_code` | string | no | Filter to a specific gate |

#### Example

```bash
curl "https://your-app.test/api/v1/gates/status?at=2026-05-10T10:00:00Z" \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": [
    {
      "gate_id": 1,
      "gate_code": "A1",
      "status": "occupied",
      "occupied_until": "2026-05-10T11:30:00.000000Z",
      "flight": {
        "id": 7,
        "icao24": "3c4b26",
        "direction": "arrival"
      }
    },
    {
      "gate_id": 2,
      "gate_code": "A2",
      "status": "maintenance",
      "occupied_until": null,
      "flight": null
    },
    {
      "gate_id": 3,
      "gate_code": "A3",
      "status": "free",
      "occupied_until": null,
      "flight": null
    }
  ]
}
```

---

### `GET /gates/unavailabilities`

List gate unavailability windows (maintenance, cleaning, etc.). Filterable by gate and date range. Requires an **API key** with the `read` scope.

Results are ordered by `start_at` ascending.

#### Query Parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `gate_id` | integer | no | Filter by gate ID |
| `from` | datetime | no | Only unavailabilities overlapping with this start date |
| `to` | datetime | no | Only unavailabilities overlapping with this end date (must be on or after `from`) |
| `per_page` | integer | no | Results per page (1–100, default 15) |
| `page` | integer | no | Page number |

#### Example

```bash
curl "https://your-app.test/api/v1/gates/unavailabilities?gate_id=3&from=2026-05-01&to=2026-05-31" \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": [
    {
      "id": 1,
      "gate_id": 3,
      "start_at": "2026-05-10T08:00:00.000000Z",
      "end_at": "2026-05-10T12:00:00.000000Z",
      "reason": "Scheduled maintenance",
      "created_at": "2026-04-28T14:00:00.000000Z",
      "updated_at": "2026-04-28T14:00:00.000000Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 15,
    "last_page": 1,
    "total": 1
  }
}
```

---

### `POST /gates/unavailabilities`

Mark a gate as unavailable for a period of time. Requires an **API key** with the `write` scope. Supports the optional [`Idempotency-Key` header](#idempotency).

A window is identified by its gate and interval (`gate_id`, `start_at`, `end_at`): repeating the same request returns the existing window (still `201`) instead of booking it twice, so retries are safe even without an `Idempotency-Key`.

#### Request Body

| Field | Type | Required | Rules |
|-------|------|----------|-------|
| `gate_id` | integer | yes | Must reference an existing gate |
| `start_at` | datetime | yes | Start of the unavailability window |
| `end_at` | datetime | yes | End of the unavailability window (must be after `start_at`) |
| `reason` | string | no | Optional reason (max 255 characters) |

#### Example

```bash
curl -X POST https://your-app.test/api/v1/gates/unavailabilities \
  -H "X-Api-Key: your-api-key" \
  -H "Content-Type: application/json" \
  -d '{
    "gate_id": 3,
    "start_at": "2026-05-10T08:00:00Z",
    "end_at": "2026-05-10T12:00:00Z",
    "reason": "Maintenance"
  }'
```

#### Response (`201 Created`)

```json
{
  "data": {
    "id": 1,
    "gate_id": 3,
    "start_at": "2026-05-10T08:00:00.000000Z",
    "end_at": "2026-05-10T12:00:00.000000Z",
    "reason": "Maintenance",
    "created_at": "2026-04-30T09:15:00.000000Z",
    "updated_at": "2026-04-30T09:15:00.000000Z"
  }
}
```

> The `reason` field is optional — omit it or send `null` if you don't need one.

---

### `DELETE /gates/unavailabilities/{id}`

Delete a gate unavailability window — for example when the maintenance is
cancelled or the window was booked by mistake. The gate becomes allocatable
again for that period. Requires an **API key** with the `write` scope.

Deleting is permanent. Repeating the request returns `404` (`not_found`),
which a retrying client can treat as "already deleted".

#### Example

```bash
curl -X DELETE https://your-app.test/api/v1/gates/unavailabilities/1 \
  -H "X-Api-Key: your-api-key"
```

#### Response (`204 No Content`)

An empty body. An unknown id returns `404`:

```json
{
  "code": "not_found",
  "message": "Gate unavailability not found."
}
```

---

### `GET /statistics`

Return period-scoped statistics useful for building dashboards. Requires an **API key** with the `read` scope.

All metrics are scoped strictly to the requested `from`/`to` interval. The endpoint does not call any external APIs and returns immediately.

#### Query Parameters

| Param | Type | Required | Description |
|-------|------|----------|-------------|
| `from` | datetime | **yes** | Start of the period (ISO 8601 or any parseable date) |
| `to` | datetime | **yes** | End of the period — must be after `from`, at most 92 days later |

The range is capped at 92 days — one full calendar quarter — because peak detection
scans the period hour by hour, so cost grows with the window. For longer horizons,
aggregate across multiple requests — a year is four quarterly windows.

#### Example

```bash
curl "https://your-app.test/api/v1/statistics?from=2026-04-01T00:00:00Z&to=2026-04-30T23:59:59Z" \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": {
    "period": {
      "from": "2026-04-01T00:00:00+00:00",
      "to": "2026-04-30T23:59:59+00:00"
    },
    "gates": {
      "total": 12,
      "active": 10,
      "had_unavailability": 2,
      "utilization_rate": 0.75,
      "average_turnaround_minutes": 22
    },
    "flights": {
      "total": 628,
      "arrivals": 314,
      "departures": 314,
      "unallocated": 38,
      "allocation_rate": 0.94
    },
    "allocations": {
      "total": 590,
      "average_duration_minutes": 90,
      "shortest_duration_minutes": 45,
      "longest_duration_minutes": 210
    },
    "peak": {
      "busiest_hour": "17:00",
      "max_simultaneous_gates": 10,
      "busiest_date": "2026-04-15",
      "busiest_date_allocations": 32
    },
    "top_gates": [
      { "gate_code": "G1", "allocations_count": 48 },
      { "gate_code": "G5", "allocations_count": 42 },
      { "gate_code": "G3", "allocations_count": 39 },
      { "gate_code": "G8", "allocations_count": 35 },
      { "gate_code": "G2", "allocations_count": 30 }
    ],
    "unavailability": {
      "total_events": 5,
      "total_downtime_minutes": 300,
      "affected_gates": 2,
      "most_common_reason": "Scheduled maintenance"
    },
    "generated_at": "2026-04-30T15:10:00+00:00"
  }
}
```

#### Field Reference

**`period`**

| Field | Description |
|-------|-------------|
| `from` | Start of the requested period (echoed back as ISO 8601) |
| `to` | End of the requested period (echoed back as ISO 8601) |

**`gates`**

| Field | Description |
|-------|-------------|
| `total` | Total number of gates in the system |
| `active` | Gates that had at least one allocation during the period |
| `had_unavailability` | Gates that had at least one unavailability window overlapping the period |
| `utilization_rate` | `sum(occupied_minutes) / (total_gates × period_minutes)` — 0 to 1 |
| `average_turnaround_minutes` | Average gap between consecutive allocations on the same gate (`null` if fewer than 2 allocations per gate) |

**`flights`**

| Field | Description |
|-------|-------------|
| `total` | Flights with `first_seen_at` within the period |
| `arrivals` | Subset with `direction = arrival` |
| `departures` | Subset with `direction = departure` |
| `unallocated` | Flights in the period without a gate assignment |
| `allocation_rate` | `(total - unallocated) / total` — 0 to 1 (`0` when no flights) |

**`allocations`**

| Field | Description |
|-------|-------------|
| `total` | Allocations whose window overlaps the period |
| `average_duration_minutes` | Mean of `occupied_until - occupied_from` in minutes (`null` when no allocations) |
| `shortest_duration_minutes` | Shortest single allocation (`null` when no allocations) |
| `longest_duration_minutes` | Longest single allocation (`null` when no allocations) |

**`peak`**

| Field | Description |
|-------|-------------|
| `busiest_hour` | Hour slot (e.g. `"17:00"`) with the most simultaneous allocations; `null` when the period has no allocations |
| `max_simultaneous_gates` | Number of gates occupied at the same time during `busiest_hour` |
| `busiest_date` | Calendar date (e.g. `"2026-04-15"`) with the most overlapping allocations; `null` when the period has no allocations |
| `busiest_date_allocations` | Allocation count on `busiest_date` |

**`top_gates`**

Array of up to 5 gates ordered by allocation count descending.

| Field | Description |
|-------|-------------|
| `gate_code` | Gate identifier (e.g. `"G1"`) |
| `allocations_count` | Number of allocations in the period |

**`unavailability`**

| Field | Description |
|-------|-------------|
| `total_events` | Unavailability records overlapping the period |
| `total_downtime_minutes` | Sum of downtime clipped to the period boundaries |
| `affected_gates` | Distinct gate count with at least one unavailability event |
| `most_common_reason` | Most frequently used `reason` string (`null` if all reasons are null or no events) |

#### Validation Errors (`422`)

```json
{
  "code": "validation_failed",
  "message": "The request failed validation.",
  "errors": {
    "to": ["The to field must be a date after from."]
  }
}
```

---

### `POST /system/sync-now`

Trigger a flight sync on demand. Fetches the latest flights from OpenSky and allocates them to gates. Requires an **API key** with the `sync` scope.

This endpoint is **rate limited** to 1 request per 2 minutes (per API key) and uses a lock to prevent overlapping syncs.

#### Example

```bash
curl -X POST https://your-app.test/api/v1/system/sync-now \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": {
    "arrivals_fetched": 5,
    "departures_fetched": 3,
    "allocation": {
      "processed": 8,
      "assigned": 7,
      "unassigned": 1,
      "skipped_stale": 0,
      "errors": []
    },
    "status": "completed",
    "failure_reason": null
  }
}
```

`status` is the run's recorded outcome — `completed`, `degraded` (a fetch fell back to
cached data), or `failed` (no source answered) — with the cause in `failure_reason`,
so a sync that fetched nothing never reads as a quiet success.
`allocation.errors` lists the IDs of flights whose allocation attempt failed unexpectedly.
Each run considers a bounded batch (100 flights), never-attempted flights first and then
the least recently attempted — so a backlog of unplaceable flights rotates through the
batch instead of starving fresh arrivals.
`allocation.skipped_stale` counts flights left unallocated for longer than the staleness
cutoff (24h by default): they are no longer considered for a gate and age out of the
database after `UNALLOCATED_FLIGHT_RETENTION_DAYS`.

#### Response (`409 Conflict`) — sync already in progress

```json
{
  "code": "sync_in_progress",
  "message": "A sync is already in progress. Please try again later."
}
```

#### Response (`429 Too Many Requests`) — rate limited

Returned if more than 1 request is made within a 2-minute window.

---

### `GET /system/health`

Return a lightweight health summary for the scheduler, database, sync process, and gates. Requires an **API key** with the `read` scope.

This endpoint is intentionally cheap — it checks database connectivity and reads a few counts. It does not call any external APIs. The sync timestamp is the latest fully live sync; fallback-backed runs do not advance it.

#### Example

```bash
curl https://your-app.test/api/v1/system/health \
  -H "X-Api-Key: your-api-key"
```

#### Response (`200 OK`)

```json
{
  "data": {
    "status": "healthy",
    "database": {
      "status": "ok"
    },
    "sync": {
      "last_synced_at": "2026-04-30T14:24:04+00:00"
    },
    "flights": {
      "total": 628
    },
    "gates": {
      "total": 10,
      "active_allocations": 3,
      "active_unavailabilities": 1
    },
    "checked_at": "2026-04-30T14:58:56+00:00"
  }
}
```

| Field | Description |
|-------|-------------|
| `status` | `healthy` if database is reachable, `degraded` otherwise |
| `database.status` | `ok` or `unreachable` |
| `sync.last_synced_at` | ISO 8601 timestamp of the latest fully live sync (null if none completed) |
| `flights.total` | Total number of flights stored in the database |
| `gates.total` | Total number of gates |
| `gates.active_allocations` | Allocations active right now |
| `gates.active_unavailabilities` | Unavailability windows active right now |
| `checked_at` | ISO 8601 timestamp when the health check ran |

#### Response (`503 Service Unavailable`) — database unreachable

If the API-key lookup succeeds but a later health query fails, all database-backed fields are returned as `null` in the detailed response below. If the database is unavailable during API-key authentication, middleware fails closed before this controller runs and returns:

```json
{
  "code": "service_unavailable",
  "message": "Service unavailable."
}
```

The detailed degraded response is:

```json
{
  "data": {
    "status": "degraded",
    "database": { "status": "unreachable" },
    "sync": { "last_synced_at": null },
    "flights": { "total": null },
    "gates": {
      "total": null,
      "active_allocations": null,
      "active_unavailabilities": null
    },
    "checked_at": "2026-04-30T14:58:56+00:00"
  }
}
```

---

### `GET /system/status`

Return safe operational information for the latest flight sync and the current OpenSky circuit-breaker state. Requires an **API key** with the `read` scope. It does not expose credentials, provider payloads, cache keys, or exception traces.

#### Response (`200 OK`)

```json
{
  "data": {
    "sync": {
      "last_successful_at": "2026-08-31T10:00:00.000000Z",
      "last_failed_at": null,
      "last_run": {
        "status": "degraded",
        "trigger": "scheduled",
        "started_at": "2026-08-31T10:00:00.000000Z",
        "finished_at": "2026-08-31T10:00:04.000000Z",
        "arrivals_source": "fallback",
        "departures_source": "live",
        "failure_reason": "arrivals_circuit_breaker_open"
      }
    },
    "opensky": {
      "arrivals": { "breaker_state": "open" },
      "departures": { "breaker_state": "closed" }
    }
  }
}
```

Sync run statuses:

- `completed`: arrivals and departures both used live OpenSky data.
- `degraded`: at least one direction used cached fallback data.
- `failed`: a direction had neither live nor fallback data, an unexpected sync error occurred, or the run was abandoned by a killed worker (`failure_reason: "abandoned_run"`, applied by the next sync).

A quiet interval is not a failure: OpenSky reports "no flights in this period" as
a 404, which the sync treats as a live, empty answer — the run completes with a
fetched count of 0.
