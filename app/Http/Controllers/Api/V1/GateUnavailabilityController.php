<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiErrorCode;
use App\Http\Controllers\Concerns\RespondsWithPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListGateUnavailabilitiesRequest;
use App\Http\Requests\Api\V1\StoreGateUnavailabilityRequest;
use App\Http\Resources\Api\V1\GateUnavailabilityResource;
use App\Models\GateUnavailability;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

#[Group('Gates')]
class GateUnavailabilityController extends Controller
{
    use RespondsWithPagination;

    /**
     * List gate unavailabilities
     *
     * Maintenance and blocking windows, filterable by gate and date range,
     * ordered by start time.
     */
    public function index(ListGateUnavailabilitiesRequest $request): JsonResponse
    {
        $query = GateUnavailability::query();

        if ($request->filled('gate_id')) {
            $query->where('gate_id', $request->integer('gate_id'));
        }

        if ($request->filled('from')) {
            $query->where('end_at', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->where('start_at', '<=', $request->input('to'));
        }

        $unavailabilities = $query->orderBy('start_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'data' => GateUnavailabilityResource::collection($unavailabilities->items()),
            'meta' => $this->paginationMeta($unavailabilities),
        ]);
    }

    /**
     * Create a gate unavailability
     *
     * Marks a gate unavailable for a period (maintenance, cleaning, repairs).
     * The gate is skipped by the allocator while the window is active.
     * A window is identified by its gate and interval: repeating the same
     * request returns the existing window instead of booking it twice.
     */
    public function store(StoreGateUnavailabilityRequest $request): JsonResponse
    {
        // Race-safe behind the unique (gate_id, start_at, end_at) index:
        // of two concurrent identical requests, the loser gets the winner's
        // row. The datetimes are parsed first so the recovery lookup compares
        // the same normalized values the cast stores.
        $unavailability = GateUnavailability::createOrFirst(
            [
                'gate_id' => $request->validated('gate_id'),
                'start_at' => Carbon::parse($request->validated('start_at')),
                'end_at' => Carbon::parse($request->validated('end_at')),
            ],
            ['reason' => $request->validated('reason')],
        );

        return response()->json(['data' => new GateUnavailabilityResource($unavailability)], 201);
    }

    /**
     * Delete a gate unavailability
     *
     * Removes a maintenance or blocking window, for example when the work is
     * cancelled or was booked by mistake. The gate becomes allocatable again
     * for that period. Deleting is permanent; repeating the request returns 404.
     */
    public function destroy(int $unavailability): Response|JsonResponse
    {
        $window = GateUnavailability::find($unavailability);

        if (! $window) {
            // Literal array (not the enum helper) so Scramble can infer the
            // response schema for the spec.
            return response()->json([
                'code' => ApiErrorCode::NotFound->value,
                'message' => 'Gate unavailability not found.',
            ], 404);
        }

        $window->delete();

        return response()->noContent();
    }
}
