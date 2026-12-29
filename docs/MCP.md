# MCP Server

The API is also consumable by AI agents through the
[Model Context Protocol](https://modelcontextprotocol.io): the same scoped
keys, the same rate limits, and the same guarantees, exposed as tools an
agent can call directly.

## Connecting

The server speaks streamable HTTP at **`/mcp`**, authenticated with the same
`X-Api-Key` header as the REST API:

```bash
claude mcp add --transport http gate-scheduler https://your-app.test/mcp --header "X-Api-Key: <your key>"
```

Any MCP client works the same way (claude.ai custom connectors, MCP
Inspector, etc.) â€” point it at `/mcp` and send the key as a header.

For local development there is also an operator-run stdio transport
(unscoped by design, since it is launched by whoever owns the shell; it is
not registered in production, where every caller comes through the scoped
HTTP route):

```bash
php artisan mcp:start gate-scheduler
```

and the bundled inspector: `php artisan mcp:inspector mcp`.

## Tools

What an agent sees depends on its key: **tools outside the key's scopes are
not just refused â€” they are absent from the tool list**, so a read-only key
cannot even attempt a write.

| Tool | Scope | What it does |
|------|-------|--------------|
| `get-gate-status` | `read` | Every gate's status (free/occupied/maintenance) at a time |
| `find-free-gate` | `read` | Gates free for a whole time window (no allocation, no maintenance) |
| `list-allocations` | `read` | Flight-to-gate allocations with gate and flight |
| `list-unavailabilities` | `read` | Maintenance/blocking windows |
| `create-unavailability` | `write` | Create a maintenance window (REST validation rules apply) |
| `delete-unavailability` | `write` | Delete a maintenance window by id (e.g. cancelled work) |
| `get-statistics` | `read` | Period-scoped KPIs (92-day cap, as on REST) |
| `get-system-status` | `read` | Last sync run, outcome, circuit-breaker state |
| `trigger-sync` | `sync` | Run a flight sync now; reports `sync_in_progress` if one is running |

Tool errors reuse the REST error-code vocabulary (`insufficient_scope: â€¦`,
`sync_in_progress: â€¦`, `validation_failed: â€¦`), so an agent can branch on the
same stable codes documented in [API.md](API.md#error-codes).

## Resources

- `gate-scheduler://openapi.json` â€” the full OpenAPI 3.1 contract.
- `gate-scheduler://docs/api.md` â€” the human-written API guide.

An agent that needs detail beyond the tools can read the entire REST
contract without leaving the protocol.

## Rate limits and auth

The `/mcp` route runs behind the same middleware as the data endpoints:
`auth.apikey` (401/503 with error codes, fail-closed), `throttle:api-key`
(the key's per-minute limit, `Retry-After` on 429), and the request-id
middleware, so an agent's calls are traceable in the logs by `X-Request-Id`
exactly like REST calls.

The expensive endpoint keeps its own limit: a sync runs the OpenSky fetch
in-process, so `trigger-sync` allows one per two minutes per key — the same
budget the REST route gets from `throttle:sync-now`. Route middleware cannot
single out one tool on a shared transport, so the tool enforces it and
answers `rate_limited: …` in between.

A scope check with no key behind it fails closed, as the rate limiters do:
the stdio transport is unscoped because it is the console, never because a
key happened to be missing. One credential, one policy, two protocols.
