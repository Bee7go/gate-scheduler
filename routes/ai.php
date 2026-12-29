<?php

use App\Http\Middleware\AssignRequestId;
use App\Mcp\Servers\GateSchedulerServer;
use Laravel\Mcp\Facades\Mcp;

// The MCP transport reuses the REST API's auth and per-key rate limit:
// clients send the same X-Api-Key header, and the key's scopes decide
// which tools are even visible (each tool's shouldRegister). The package
// registers this file outside the `api` middleware group, so the request-id
// middleware is named here — without it nothing an agent does is traceable
// in the logs.
Mcp::web('/mcp', GateSchedulerServer::class)
    ->middleware([AssignRequestId::class, 'auth.apikey', 'throttle:api-key']);

// Operator-run stdio transport for local development (unscoped by design,
// since it is launched by whoever owns the shell). Not registered in
// production, where every caller should come through the scoped HTTP route.
if (! app()->isProduction()) {
    Mcp::local('gate-scheduler', GateSchedulerServer::class);
}
