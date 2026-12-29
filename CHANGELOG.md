# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
See the [versioning policy](docs/API.md#versioning) for what a version promises API clients.

## [Unreleased]

### Breaking

- `scopes` is now **required** when creating an API key, so every key's
  access is an explicit choice. Existing keys with no scopes were migrated
  with all three scopes — their access is unchanged. Under the versioning
  policy, tightening validation is a breaking change; it is made knowingly
  while the API has no external consumers.
- The key-management endpoints (`/api-keys`) are now rate limited per user
  (default 30 requests/minute, `BEARER_RATE_LIMIT_PER_MINUTE`).
- A gate unavailability is identified by its gate and window: repeating the
  same `POST /gates/unavailabilities` returns the existing window (still
  `201`) instead of creating a duplicate, enforced by a unique index that
  also makes concurrent retries race-safe. Pre-existing exact duplicates are
  collapsed by the migration.

### Added

- An MCP server at `/mcp` (streamable HTTP; stdio for local development)
  exposing the API to AI agents behind the same `X-Api-Key` auth and per-key
  rate limits. The key's scopes decide which tools are visible, `trigger-sync`
  keeps the REST endpoint's one-sync-per-two-minutes budget, repeating
  `create-unavailability` is a no-op, and tool errors reuse the documented
  error-code vocabulary. See `docs/MCP.md`.
- `DELETE /gates/unavailabilities/{id}` (scope `write`), and a matching
  `delete-unavailability` MCP tool, so a cancelled or mistaken maintenance
  window can be removed and the gate becomes allocatable again.
- Self-registration can be disabled (`REGISTRATION_ENABLED=false`,
  recommended in production); accounts are then created with
  `php artisan app:create-user`.
- An idempotency reservation abandoned by a hard-killed process releases
  after 60 seconds instead of locking the key for the full 24-hour window,
  and the in-progress `409` carries a `Retry-After` header.

- A data-retention policy, enforced: sync-run history is pruned after 90 days
  (`SYNC_RUN_RETENTION_DAYS`) and expired bearer tokens 7 days after expiry
  (`AUTH_TOKEN_PRUNE_AFTER_DAYS`). The full retention matrix, a monitoring
  runbook, and migration rules are documented in the deployment guide and
  `docs/MIGRATIONS.md`.
- `SECURITY.md` with private vulnerability reporting and a zero-downtime
  API-key rotation runbook; a dependency security audit (`composer audit`)
  runs in CI, with Dependabot keeping dependencies current.
- A machine-readable `code` on every error the API defines (for example
  `validation_failed`, `insufficient_scope`, `rate_limited`,
  `method_not_allowed`), drawn from a documented catalog so clients can
  branch on codes instead of message wording. Additive: existing fields,
  status codes, and message texts are unchanged; only plain `500` and
  maintenance `503` responses carry no code.

### Changed

- Passwords are hashed with Argon2id instead of bcrypt. Existing bcrypt
  hashes keep verifying and are upgraded transparently on the next
  successful login.
- Validation errors (`422`) now carry a stable summary message
  (`The request failed validation.`); the per-field detail remains in
  `errors`. The malformed `Idempotency-Key` response uses the same shape.

## [1.1.0] - 2026-11-18

### Added

- API-key scopes (`read`, `write`, `sync`), chosen at key creation. Keys
  without scopes remain unrestricted; a request outside a key's scopes
  returns `403`.
- Per-key rate limiting on all data endpoints (default 60 requests/minute,
  adjustable per key by the operator), with
  `X-RateLimit-Limit`/`X-RateLimit-Remaining` headers and `Retry-After` on
  `429`.
- Optional `Idempotency-Key` header on `POST /api-keys` and
  `POST /gates/unavailabilities`: retries within 24 hours replay the recorded
  response; reusing a key with a different request returns `409`. Recorded
  responses are encrypted at rest and pruned after the replay window.
- `X-Request-Id` on every response, also attached to all log entries written
  for that request. Well-formed client-supplied ids are echoed back.
- OpenAPI linting (Redocly) in CI alongside the spec drift check.
- The OpenAPI document now declares the project's MIT license.
- Errors under `/api` always render as JSON, even without an
  `Accept: application/json` header — the API never answers with a browser
  redirect.

### Fixed

- Flight syncs no longer fail for up to 25 minutes of every hour: the OpenSky
  token is now cached for its own `expires_in` (minus a safety margin) instead
  of a fixed 55 minutes, and a 401 discards the cached token and retries once
  with a fresh one.
- A sync's outcome is no longer hidden from the caller: the sync-now response
  (REST and MCP) now carries `status` and `failure_reason` alongside the
  counts, matching what `/system/status` records.
- A returning aircraft gets a gate again: a flight row is now one *visit*
  (unique per aircraft, airport, direction, and first-seen time), so an
  aircraft seen again on a later day becomes a new allocatable flight instead
  of keeping its original `first_seen_at` forever.
- The gate allocator no longer starves: flights left unallocated for longer
  than 24 hours (`GATE_ALLOCATION_MAX_AGE_HOURS`) are skipped instead of
  permanently filling the oldest-first batch and keeping live flights from
  ever being considered, and within the batch never-attempted flights now go
  first with blocked ones retried in rotation (`allocation_attempted_at`), so
  a backlog under the 100-flight cap cannot crowd out fresh arrivals either.
  The sync summary reports stale flights as `skipped_stale`,
  and never-allocated flights are pruned after 7 days
  (`UNALLOCATED_FLIGHT_RETENTION_DAYS`); allocated flights are kept for
  statistics. Gate codes also sort naturally everywhere (G2 before G10) —
  in gate status, free-gate lookups, and the allocation strategies.
- Sync runs abandoned by a killed worker no longer stay `running` forever:
  the next sync marks them `failed` (`abandoned_run`).
- Date parameter examples in the OpenAPI document now conform to their declared
  `date-time` format.

## [1.0.0] - 2026-11-14

First stable release. This version defines the `v1` API contract.

### Added

- Flight ingestion from the OpenSky Network (arrivals and departures), with retry,
  circuit breaker, and cached fallback when the upstream API is unavailable.
- Automatic gate allocation with four configurable strategies: `greedy`,
  `least_used`, `round_robin`, and `earliest_available`.
- REST API under `/api/v1` with two-layer authentication: Bearer tokens for
  account actions and API keys (`X-Api-Key`) for data endpoints. Both are stored
  as SHA-256 hashes and shown only once at creation.
- Endpoints for allocations, gate status, gate unavailabilities, period-scoped
  statistics, on-demand sync, and system health/status.
- Unified list responses: paginated endpoints (allocations, gate
  unavailabilities, API keys) share a `{data, meta}` envelope with validated
  `per_page` (1–100) and `page` parameters.
- Interactive API documentation served at `/docs/api`, backed by an OpenAPI 3.1
  document (`docs/openapi.json`) generated from the controllers and validation
  rules, with a CI check that fails when the committed spec drifts from the
  code.
- Scheduled background jobs (flight sync every 2 minutes, allocation reports
  every 3 minutes) with bounded retries and failed-job recording. A shared cache
  lock guarantees a single sync at a time across the API, queue, and CLI.
- Fail-closed authentication: if the database is unreachable, protected
  endpoints return `503` instead of bypassing authentication, on both the
  API-key and Bearer-token layers.
- Rate limiting on authentication endpoints (10 requests/minute per IP) and on
  on-demand sync.
- Sync observability: sync runs are recorded with their outcome (completed,
  degraded, or failed) and exposed via `GET /system/status`.
- CI pipeline running code style checks and the full test suite on both SQLite
  and PostgreSQL 17.
- Deployment guide for a single-VM Docker Compose topology (API, worker,
  scheduler, PostgreSQL, Redis, Caddy).

[Unreleased]: https://github.com/Bee7go/gate-scheduler/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/Bee7go/gate-scheduler/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Bee7go/gate-scheduler/releases/tag/v1.0.0
