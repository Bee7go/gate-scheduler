<?php

namespace App\Services\GateAllocation;

use App\Models\Flight;
use App\Models\Gate;
use App\Models\GateAllocation;
use App\Services\GateAllocation\Strategies\GateSelectionStrategyInterface;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class GateAllocatorService
{
    public function __construct(
        private readonly GateAvailabilityService $availabilityService,
        private readonly GateSelectionStrategyInterface $gateSelectionStrategy
    ) {}

    /**
     * Process unallocated flights and assign them to gates
     *
     * @return array{processed: int, assigned: int, unassigned: int, skipped_stale: int, errors: list<int>}
     *
     * @scramble-return array{processed: int, assigned: int, unassigned: int, skipped_stale: int, errors: list<int>}
     */
    public function assignUnallocatedFlights(int $limit = 100): array
    {
        if ($limit <= 0) {
            throw new InvalidArgumentException('Limit must be greater than 0.');
        }

        $cutoff = now()->subHours((int) config('services.gates.allocation_max_age_hours'));

        $flights = $this->getUnallocatedFlights($limit, $cutoff);

        // Stamp the whole batch up front: an attempt counts for the rotation
        // whether it ends assigned, unassigned, or in an error.
        if ($flights->isNotEmpty()) {
            Flight::whereIn('id', $flights->pluck('id'))
                ->update(['allocation_attempted_at' => now()]);
        }

        $stats = [
            'processed' => 0,
            'assigned' => 0,
            'unassigned' => 0,
            'skipped_stale' => Flight::query()
                ->doesntHave('gateAllocation')
                ->whereNotNull('first_seen_at')
                ->where('first_seen_at', '<', $cutoff)
                ->count(),
            'errors' => [],
        ];

        foreach ($flights as $flight) {
            $stats['processed']++;

            try {
                $gate = $this->allocateFlightToGate($flight);

                if ($gate) {
                    $stats['assigned']++;
                } else {
                    $stats['unassigned']++;
                }
            } catch (Exception $e) {
                Log::error('gates.allocate.failed', [
                    'flight_id' => $flight->id,
                    'message' => $e->getMessage(),
                ]);
                $stats['errors'][] = $flight->id;
            }
        }

        return $stats;
    }

    /**
     * Allocate a flight to a gate
     */
    private function allocateFlightToGate(Flight $flight): ?Gate
    {
        if (! $flight->first_seen_at) {
            Log::warning('gates.allocate.missing_first_seen_at', [
                'flight_id' => $flight->id,
            ]);

            return null;
        }
        $from = $flight->first_seen_at;
        $until = (clone $from)->addMinutes((int) config('services.gates.occupation_minutes'));

        $gates = $this->gateSelectionStrategy->getOrderedGates($flight->first_seen_at);

        foreach ($gates as $gate) {
            if ($this->availabilityService->isGateAvailable($gate->id, $from, $until)) {
                GateAllocation::create([
                    'gate_id' => $gate->id,
                    'flight_id' => $flight->id,
                    'occupied_from' => $from,
                    'occupied_until' => $until,
                ]);

                $this->gateSelectionStrategy->onGateAllocated($gate);

                Log::info('gates.allocate.success', [
                    'flight_id' => $flight->id,
                    'gate_id' => $gate->id,
                ]);

                return $gate;
            }
        }

        Log::info('gates.allocate.no_gate_available', [
            'flight_id' => $flight->id,
        ]);

        return null;
    }

    /**
     * Fetch flights waiting for allocation
     */
    /**
     * Never-attempted flights come first (fresh arrivals get a gate at once),
     * then the least recently attempted — so a blocked backlog rotates through
     * the bounded batch instead of monopolizing it and starving new flights.
     * The null check is spelled out because SQLite and Postgres disagree on
     * where ASC puts NULLs.
     */
    private function getUnallocatedFlights(int $limit, DateTimeInterface $cutoff): Collection
    {
        return Flight::query()
            ->doesntHave('gateAllocation')
            ->whereNotNull('first_seen_at')
            ->where('first_seen_at', '>=', $cutoff)
            ->orderByRaw('(allocation_attempted_at is not null) asc')
            ->orderBy('allocation_attempted_at')
            ->orderBy('first_seen_at')
            ->limit($limit)
            ->get(['id', 'first_seen_at']);
    }
}
