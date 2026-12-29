<?php

namespace App\Mcp\Tools;

use App\Http\Resources\Api\V1\GateUnavailabilityResource;
use App\Models\GateUnavailability;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('list-unavailabilities')]
class ListUnavailabilitiesTool extends ScopedTool
{
    protected string $description = 'Gate maintenance and blocking windows, newest first, optionally filtered by gate code. Requires the read scope.';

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
            'gate_code' => $schema->string()->description('Limit to a single gate code, e.g. A1.'),
            'limit' => $schema->integer()->description('Rows to return, 1-100; default 20.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $validated = $this->validated($request, [
            'gate_code' => ['nullable', 'string', 'max:10'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $windows = GateUnavailability::query()
            ->with('gate')
            ->when($validated['gate_code'] ?? null, fn ($query, $code) => $query
                ->whereHas('gate', fn ($gate) => $gate->where('code', $code)))
            ->orderByDesc('start_at')
            ->limit($validated['limit'] ?? 20)
            ->get();

        return Response::structured([
            'data' => GateUnavailabilityResource::collection($windows)->resolve(),
        ]);
    }
}
