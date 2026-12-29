<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Resources\OpenApiSpecResource;
use App\Mcp\Servers\GateSchedulerServer;
use App\Mcp\Tools\CreateUnavailabilityTool;
use App\Mcp\Tools\DeleteUnavailabilityTool;
use App\Mcp\Tools\FindFreeGateTool;
use App\Mcp\Tools\GetGateStatusTool;
use App\Mcp\Tools\GetStatisticsTool;
use App\Mcp\Tools\ScopedTool;
use App\Mcp\Tools\TriggerSyncTool;
use App\Models\ApiKey;
use App\Models\Flight;
use App\Models\Gate;
use App\Models\GateAllocation;
use App\Models\GateUnavailability;
use App\Services\Flights\FlightSyncService;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request as McpRequest;
use Mockery;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class GateSchedulerMcpTest extends TestCase
{
    use RefreshDatabase;

    private function authenticateKey(array $scopes): ApiKey
    {
        $key = ApiKey::create([
            'name' => 'mcp key',
            'key' => hash('sha256', 'mcp-plain-key'),
            'scopes' => $scopes,
        ]);

        // What the auth.apikey middleware does on the HTTP transport.
        $this->app['request']->attributes->set('apiKey', $key);

        return $key;
    }

    private function mcpPost(string $plainKey, string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', array_filter([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params ?: null,
        ]), [
            'X-Api-Key' => $plainKey,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    public function test_gate_status_tool_returns_every_gate(): void
    {
        $this->authenticateKey(['read']);
        Gate::create(['code' => 'A1']);
        Gate::create(['code' => 'B2']);

        GateSchedulerServer::tool(GetGateStatusTool::class, [])
            ->assertOk()
            ->assertSee('A1')
            ->assertSee('B2');
    }

    public function test_find_free_gate_excludes_gates_under_maintenance(): void
    {
        $this->authenticateKey(['read']);
        $free = Gate::create(['code' => 'A1']);
        $blocked = Gate::create(['code' => 'B2']);

        GateUnavailability::create([
            'gate_id' => $blocked->id,
            'start_at' => '2026-12-01T08:00:00Z',
            'end_at' => '2026-12-01T12:00:00Z',
            'reason' => 'maintenance',
        ]);

        GateSchedulerServer::tool(FindFreeGateTool::class, [
            'start_at' => '2026-12-01T09:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
        ])
            ->assertOk()
            ->assertSee('A1')
            ->assertDontSee('B2')
            // The id is returned alongside the code, so the gate just found
            // can be passed straight to create-unavailability.
            ->assertSee('"gate_id":'.$free->id);
    }

    public function test_find_free_gate_excludes_gates_with_an_overlapping_allocation(): void
    {
        $this->authenticateKey(['read']);
        Gate::create(['code' => 'A1']);
        $occupied = Gate::create(['code' => 'B2']);

        $flight = Flight::create([
            'icao24' => 'abc123',
            'airport_icao' => 'EHAM',
            'direction' => 'arrival',
        ]);

        GateAllocation::create([
            'gate_id' => $occupied->id,
            'flight_id' => $flight->id,
            'occupied_from' => '2026-12-01T09:30:00Z',
            'occupied_until' => '2026-12-01T11:00:00Z',
        ]);

        GateSchedulerServer::tool(FindFreeGateTool::class, [
            'start_at' => '2026-12-01T09:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
        ])
            ->assertOk()
            ->assertSee('A1')
            ->assertDontSee('B2');
    }

    public function test_find_free_gate_sorts_codes_naturally(): void
    {
        $this->authenticateKey(['read']);
        Gate::create(['code' => 'G10']);
        Gate::create(['code' => 'G2']);
        Gate::create(['code' => 'G1']);

        GateSchedulerServer::tool(FindFreeGateTool::class, [
            'start_at' => '2026-12-01T09:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
        ])
            ->assertOk()
            ->assertStructuredContentPaths([
                'free_gates.0.gate_code' => 'G1',
                'free_gates.1.gate_code' => 'G2',
                'free_gates.2.gate_code' => 'G10',
            ]);
    }

    public function test_tool_validation_failures_carry_the_rest_error_code(): void
    {
        $this->authenticateKey(['read']);

        GateSchedulerServer::tool(FindFreeGateTool::class, [
            'start_at' => '2026-12-01T10:00:00Z',
            'end_at' => '2026-12-01T09:00:00Z',
        ])
            ->assertHasErrors()
            ->assertSee('validation_failed');
    }

    public function test_statistics_tool_rejects_a_period_over_the_cap(): void
    {
        $this->authenticateKey(['read']);

        GateSchedulerServer::tool(GetStatisticsTool::class, [
            'from' => '2026-01-01T00:00:00Z',
            'to' => '2026-09-01T00:00:00Z',
        ])
            ->assertHasErrors()
            ->assertSee('validation_failed');
    }

    public function test_create_unavailability_tool_persists_a_window(): void
    {
        $this->authenticateKey(['read', 'write']);
        $gate = Gate::create(['code' => 'A1']);

        GateSchedulerServer::tool(CreateUnavailabilityTool::class, [
            'gate_id' => $gate->id,
            'start_at' => '2026-12-01T08:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
            'reason' => 'maintenance',
        ])->assertOk();

        $this->assertSame(1, GateUnavailability::count());
    }

    public function test_retrying_create_unavailability_does_not_double_book_the_gate(): void
    {
        $this->authenticateKey(['read', 'write']);
        $gate = Gate::create(['code' => 'A1']);

        $arguments = [
            'gate_id' => $gate->id,
            'start_at' => '2026-12-01T08:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
            'reason' => 'maintenance',
        ];

        GateSchedulerServer::tool(CreateUnavailabilityTool::class, $arguments)->assertOk();

        // What an agent does after a timeout: the same call again. An MCP
        // client cannot send the REST Idempotency-Key header per tool call.
        GateSchedulerServer::tool(CreateUnavailabilityTool::class, $arguments)
            ->assertOk()
            ->assertSee('"created":false');

        $this->assertSame(1, GateUnavailability::count());
    }

    public function test_delete_unavailability_tool_removes_the_window(): void
    {
        $this->authenticateKey(['read', 'write']);
        $gate = Gate::create(['code' => 'A1']);
        $window = GateUnavailability::create([
            'gate_id' => $gate->id,
            'start_at' => '2026-12-01T08:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
            'reason' => 'maintenance',
        ]);

        GateSchedulerServer::tool(DeleteUnavailabilityTool::class, ['id' => $window->id])
            ->assertOk()
            ->assertSee('"deleted":true');

        $this->assertSame(0, GateUnavailability::count());
    }

    public function test_deleting_a_missing_window_returns_a_not_found_error(): void
    {
        $this->authenticateKey(['read', 'write']);

        GateSchedulerServer::tool(DeleteUnavailabilityTool::class, ['id' => 9999])
            ->assertHasErrors()
            ->assertSee('not_found');
    }

    public function test_delete_tool_is_hidden_from_a_read_only_key(): void
    {
        $this->authenticateKey(['read']);

        $this->assertFalse((new DeleteUnavailabilityTool)->shouldRegister());
    }

    public function test_write_tool_refuses_a_read_only_key(): void
    {
        $this->authenticateKey(['read']);
        $gate = Gate::create(['code' => 'A1']);

        GateSchedulerServer::tool(CreateUnavailabilityTool::class, [
            'gate_id' => $gate->id,
            'start_at' => '2026-12-01T08:00:00Z',
            'end_at' => '2026-12-01T10:00:00Z',
        ])->assertHasErrors();

        $this->assertSame(0, GateUnavailability::count());
    }

    public function test_scope_check_fails_closed_when_no_key_is_present(): void
    {
        // No key on the request, and not the operator-run stdio transport:
        // the tool must stay unavailable rather than fall back to unscoped.
        $tool = new class extends CreateUnavailabilityTool
        {
            protected function runningLocally(): bool
            {
                return false;
            }
        };

        // Not registered, so the protocol never offers the tool at all...
        $this->assertFalse($tool->shouldRegister());

        // ...and the handler refuses it too, should anything reach it.
        $this->assertStringContainsString(
            'insufficient_scope',
            json_encode($tool->handle(new McpRequest)->content()->toTool($tool)),
        );
    }

    public function test_the_mcp_start_command_binds_the_local_transport_flag(): void
    {
        $this->assertFalse(app()->bound(ScopedTool::LOCAL_TRANSPORT));

        event(new CommandStarting('mcp:start', new ArrayInput([]), new NullOutput));

        // The real wiring, not the seam: with the flag bound, a write tool
        // registers without any key — the stdio transport is the operator.
        $this->assertTrue(app()->bound(ScopedTool::LOCAL_TRANSPORT));
        $this->assertTrue((new CreateUnavailabilityTool)->shouldRegister());
    }

    public function test_other_commands_do_not_bind_the_local_transport_flag(): void
    {
        event(new CommandStarting('queue:work', new ArrayInput([]), new NullOutput));

        $this->assertFalse(app()->bound(ScopedTool::LOCAL_TRANSPORT));
        $this->assertFalse((new CreateUnavailabilityTool)->shouldRegister());
    }

    public function test_trigger_sync_returns_the_summary(): void
    {
        $this->authenticateKey(['sync']);

        $mock = Mockery::mock(FlightSyncService::class);
        $mock->shouldReceive('sync')->once()->andReturn(['arrivals_fetched' => 2]);
        $this->app->instance(FlightSyncService::class, $mock);

        GateSchedulerServer::tool(TriggerSyncTool::class, [])
            ->assertOk()
            ->assertSee('arrivals_fetched');
    }

    public function test_trigger_sync_keeps_the_rest_endpoints_two_minute_limit(): void
    {
        $this->authenticateKey(['sync']);

        // One sync only: the second call must not reach the service, which is
        // what the REST route's throttle:sync-now limiter guarantees.
        $mock = Mockery::mock(FlightSyncService::class);
        $mock->shouldReceive('sync')->once()->andReturn(['arrivals_fetched' => 2]);
        $this->app->instance(FlightSyncService::class, $mock);

        GateSchedulerServer::tool(TriggerSyncTool::class, [])->assertOk();

        GateSchedulerServer::tool(TriggerSyncTool::class, [])
            ->assertHasErrors()
            ->assertSee('rate_limited');
    }

    public function test_trigger_sync_refuses_a_key_without_the_sync_scope(): void
    {
        $this->authenticateKey(['read', 'write']);

        $mock = Mockery::mock(FlightSyncService::class);
        $mock->shouldNotReceive('sync');
        $this->app->instance(FlightSyncService::class, $mock);

        // The tool is not registered for this key, so the call does not
        // resolve — the service is never reached either way.
        GateSchedulerServer::tool(TriggerSyncTool::class, [])
            ->assertHasErrors()
            ->assertSee('not found');
    }

    public function test_openapi_spec_is_served_as_a_resource(): void
    {
        $this->authenticateKey(['read']);

        GateSchedulerServer::resource(OpenApiSpecResource::class)
            ->assertOk()
            ->assertSee('openapi');
    }

    public function test_http_transport_requires_an_api_key(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(401)
            ->assertJson(['code' => 'authentication_failed']);
    }

    public function test_http_tool_list_is_filtered_by_the_keys_scopes(): void
    {
        ApiKey::create(['name' => 'reader', 'key' => hash('sha256', 'read-key'), 'scopes' => ['read']]);

        $response = $this->mcpPost('read-key', 'tools/list');

        $response->assertOk();
        $body = $response->getContent();

        // Exact names, as docs/MCP.md documents them: the class-derived
        // default would be get-gate-status-tool, which no agent reading the
        // guide would call.
        $this->assertStringContainsString('"name":"get-gate-status"', $body);
        $this->assertStringNotContainsString('create-unavailability', $body);
        $this->assertStringNotContainsString('delete-unavailability', $body);
        $this->assertStringNotContainsString('trigger-sync', $body);
    }

    public function test_http_tool_names_match_the_documented_ones(): void
    {
        ApiKey::create(['name' => 'all', 'key' => hash('sha256', 'all-key'), 'scopes' => ['read', 'write', 'sync']]);

        $body = $this->mcpPost('all-key', 'tools/list')->assertOk()->getContent();

        foreach ([
            'get-gate-status', 'find-free-gate', 'list-allocations', 'list-unavailabilities',
            'create-unavailability', 'delete-unavailability', 'get-statistics', 'get-system-status', 'trigger-sync',
        ] as $name) {
            $this->assertStringContainsString('"name":"'.$name.'"', $body);
        }

        $this->assertStringNotContainsString('-tool"', $body);
    }

    public function test_http_call_of_an_out_of_scope_tool_is_refused(): void
    {
        ApiKey::create(['name' => 'reader', 'key' => hash('sha256', 'read-key'), 'scopes' => ['read']]);
        $gate = Gate::create(['code' => 'A1']);

        $response = $this->mcpPost('read-key', 'tools/call', [
            'name' => 'create-unavailability',
            'arguments' => [
                'gate_id' => $gate->id,
                'start_at' => '2026-12-01T08:00:00Z',
                'end_at' => '2026-12-01T10:00:00Z',
            ],
        ]);

        // Hidden tools are not merely refused at the handler: they are absent
        // from the server's registry, so the call never resolves.
        $this->assertStringContainsString('not found', $response->getContent());
        $this->assertSame(0, GateUnavailability::count());
    }

    public function test_http_resources_are_hidden_from_a_key_without_read(): void
    {
        ApiKey::create(['name' => 'syncer', 'key' => hash('sha256', 'sync-key'), 'scopes' => ['sync']]);

        $response = $this->mcpPost('sync-key', 'resources/list');

        $response->assertOk();
        $this->assertStringNotContainsString('openapi.json', $response->getContent());
    }

    public function test_http_responses_carry_a_request_id(): void
    {
        ApiKey::create(['name' => 'reader', 'key' => hash('sha256', 'read-key'), 'scopes' => ['read']]);

        $response = $this->mcpPost('read-key', 'tools/list');

        $this->assertNotNull($response->headers->get('X-Request-Id'));
    }

    public function test_http_transport_is_rate_limited_per_key(): void
    {
        ApiKey::create([
            'name' => 'tiny',
            'key' => hash('sha256', 'tiny-key'),
            'scopes' => ['read'],
            'rate_limit_per_minute' => 1,
        ]);

        $this->mcpPost('tiny-key', 'tools/list')->assertOk();

        $response = $this->mcpPost('tiny-key', 'tools/list');

        $response->assertStatus(429)->assertJsonPath('code', 'rate_limited');
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    public function test_http_tool_validation_failures_stay_json_rpc(): void
    {
        ApiKey::create(['name' => 'reader', 'key' => hash('sha256', 'read-key'), 'scopes' => ['read']]);

        $response = $this->mcpPost('read-key', 'tools/call', [
            'name' => 'find-free-gate',
            'arguments' => ['start_at' => '2026-12-01T10:00:00Z', 'end_at' => '2026-12-01T09:00:00Z'],
        ]);

        // A JSON-RPC envelope carrying a tool error — never the REST-shaped
        // 422 the bootstrap renderer produces for api/* requests.
        $response->assertOk();
        $this->assertStringContainsString('"jsonrpc"', $response->getContent());
        $this->assertStringContainsString('validation_failed', $response->getContent());
        $this->assertStringNotContainsString('"errors"', $response->getContent());
    }

    public function test_sync_budget_is_shared_between_rest_and_mcp(): void
    {
        $this->authenticateKey(['sync']);

        // One sync total across transports: the REST call consumes the
        // budget, so the MCP tool must be refused within the same window.
        $mock = Mockery::mock(FlightSyncService::class);
        $mock->shouldReceive('sync')->once()->andReturn(['arrivals_fetched' => 1]);
        $this->app->instance(FlightSyncService::class, $mock);

        $this->postJson('/api/v1/system/sync-now', [], ['X-Api-Key' => 'mcp-plain-key'])->assertOk();

        GateSchedulerServer::tool(TriggerSyncTool::class, [])
            ->assertHasErrors()
            ->assertSee('rate_limited');
    }
}
