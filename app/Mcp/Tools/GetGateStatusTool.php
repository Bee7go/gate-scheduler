<?php

namespace App\Mcp\Tools;

use App\Services\GateStatus\GateStatusService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get-gate-status')]
class GetGateStatusTool extends ScopedTool
{
    protected string $description = 'The status of every gate — free, occupied, or maintenance — at a given time (defaults to now), optionally filtered to a single gate. Requires the read scope.';

    protected function scope(): string
    {
        return 'read';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'at' => $schema->string()->description('ISO 8601 datetime to inspect; defaults to now.'),
            'gate_code' => $schema->string()->description('Limit to a single gate code, e.g. A1.'),
        ];
    }

    public function handle(Request $request, GateStatusService $gateStatus): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $validated = $this->validated($request, [
            'at' => ['nullable', 'date'],
            'gate_code' => ['nullable', 'string', 'max:10'],
        ]);

        $at = isset($validated['at']) ? Carbon::parse($validated['at']) : now();
        $statuses = $gateStatus->statusAt($at, $validated['gate_code'] ?? null);

        return Response::structured([
            'at' => $at->toISOString(),
            'data' => $statuses->values()->all(),
        ]);
    }
}
