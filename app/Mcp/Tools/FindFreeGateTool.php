<?php

namespace App\Mcp\Tools;

use App\Models\Gate;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('find-free-gate')]
class FindFreeGateTool extends ScopedTool
{
    protected string $description = 'Gates with no allocation and no maintenance window overlapping a time window — the ones free for the whole interval. Requires the read scope.';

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
            'start_at' => $schema->string()->description('Window start, ISO 8601.')->required(),
            'end_at' => $schema->string()->description('Window end, ISO 8601; must be after start_at.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $validated = $this->validated($request, [
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date', 'after:start_at'],
        ]);

        $start = Carbon::parse($validated['start_at']);
        $end = Carbon::parse($validated['end_at']);

        $free = Gate::query()
            ->whereDoesntHave('allocations', fn ($query) => $query
                ->where('occupied_from', '<', $end)
                ->where('occupied_until', '>', $start))
            ->whereDoesntHave('unavailabilities', fn ($query) => $query
                ->where('start_at', '<', $end)
                ->where('end_at', '>', $start))
            ->get(['id', 'code'])
            ->sortBy('code', SORT_NATURAL)
            ->values();

        return Response::structured([
            'window' => ['start_at' => $start->toISOString(), 'end_at' => $end->toISOString()],
            // Both id and code: create-unavailability takes the id, so an
            // agent can block a gate it just found without a second lookup.
            'free_gates' => $free->map(fn (Gate $gate) => [
                'gate_id' => $gate->id,
                'gate_code' => $gate->code,
            ])->all(),
        ]);
    }
}
