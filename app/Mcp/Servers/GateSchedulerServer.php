<?php

namespace App\Mcp\Servers;

use App\Mcp\Resources\ApiGuideResource;
use App\Mcp\Resources\OpenApiSpecResource;
use App\Mcp\Tools\CreateUnavailabilityTool;
use App\Mcp\Tools\DeleteUnavailabilityTool;
use App\Mcp\Tools\FindFreeGateTool;
use App\Mcp\Tools\GetGateStatusTool;
use App\Mcp\Tools\GetStatisticsTool;
use App\Mcp\Tools\GetSystemStatusTool;
use App\Mcp\Tools\ListAllocationsTool;
use App\Mcp\Tools\ListUnavailabilitiesTool;
use App\Mcp\Tools\TriggerSyncTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Gate Scheduler')]
#[Version('1.0.0')]
#[Instructions(<<<'MD'
Airport gate scheduling: live flight allocations, gate status, maintenance
windows, and operational statistics. Authentication uses the same scoped API
keys as the REST API (X-Api-Key header); the tools you see reflect your key's
scopes (read, write, sync). Datetimes are ISO 8601 (e.g. 2026-12-01T08:00:00Z).
The full REST contract is available as the openapi.json resource.
MD)]
class GateSchedulerServer extends Server
{
    protected array $tools = [
        GetGateStatusTool::class,
        FindFreeGateTool::class,
        ListAllocationsTool::class,
        ListUnavailabilitiesTool::class,
        CreateUnavailabilityTool::class,
        DeleteUnavailabilityTool::class,
        GetStatisticsTool::class,
        GetSystemStatusTool::class,
        TriggerSyncTool::class,
    ];

    protected array $resources = [
        OpenApiSpecResource::class,
        ApiGuideResource::class,
    ];
}
