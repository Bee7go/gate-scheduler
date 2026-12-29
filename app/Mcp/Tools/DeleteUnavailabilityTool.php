<?php

namespace App\Mcp\Tools;

use App\Http\ApiErrorCode;
use App\Models\GateUnavailability;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('delete-unavailability')]
class DeleteUnavailabilityTool extends ScopedTool
{
    protected string $description = 'Delete a gate unavailability (maintenance/blocking) window by id, for example when the work is cancelled. The gate becomes allocatable again for that period. A window that does not exist (or was already deleted) returns a not_found error. Requires the write scope.';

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
            'id' => $schema->integer()->description('The unavailability id (from list-unavailabilities or create-unavailability).')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $validated = $this->validated($request, [
            'id' => ['required', 'integer'],
        ]);

        $window = GateUnavailability::find($validated['id']);

        if (! $window) {
            return Response::error(sprintf(
                '%s: No gate unavailability with id %d; it may have already been deleted.',
                ApiErrorCode::NotFound->value,
                $validated['id'],
            ));
        }

        $window->delete();

        return Response::structured([
            'deleted' => true,
            'id' => $window->id,
            'gate_id' => $window->gate_id,
        ]);
    }
}
