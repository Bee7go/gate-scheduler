<?php

namespace App\Mcp\Tools;

use App\Http\Resources\Api\V1\GateUnavailabilityResource;
use App\Models\GateUnavailability;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-unavailability')]
class CreateUnavailabilityTool extends ScopedTool
{
    protected string $description = 'Create a gate unavailability (maintenance/blocking) window. Repeating the same gate and window is a no-op that returns the existing one, so a retry cannot double-book maintenance. Requires the write scope.';

    protected function scope(): string
    {
        return 'write';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'gate_id' => $schema->integer()->description('The gate id (from find-free-gate or gate status).')->required(),
            'start_at' => $schema->string()->description('Window start, ISO 8601.')->required(),
            'end_at' => $schema->string()->description('Window end, ISO 8601; must be after start_at.')->required(),
            'reason' => $schema->string()->description('Optional reason, e.g. maintenance.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        // The same rules the REST endpoint enforces.
        $validated = $this->validated($request, [
            'gate_id' => ['required', 'integer', 'exists:gates,id'],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        // REST callers de-duplicate retries with an Idempotency-Key header,
        // which an MCP client cannot set per tool call; the gate and window
        // identify the window instead, so a retried call is a no-op. The
        // unique (gate_id, start_at, end_at) index makes this race-safe for
        // concurrent retries: firstOrCreate recovers from the constraint.
        $unavailability = GateUnavailability::firstOrCreate(
            [
                'gate_id' => $validated['gate_id'],
                'start_at' => Carbon::parse($validated['start_at']),
                'end_at' => Carbon::parse($validated['end_at']),
            ],
            ['reason' => $validated['reason'] ?? null],
        );

        return Response::structured([
            'created' => $unavailability->wasRecentlyCreated,
            'data' => (new GateUnavailabilityResource($unavailability->load('gate')))->resolve(),
        ]);
    }
}
