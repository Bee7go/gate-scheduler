<?php

namespace App\Services\GateAllocation\Strategies;

use App\Models\Gate;
use DateTimeInterface;
use Illuminate\Support\Collection;

class GreedyGateSelectionStrategy implements GateSelectionStrategyInterface
{
    public function getOrderedGates(DateTimeInterface $flightStart): Collection
    {
        return Gate::all()->sortBy('code', SORT_NATURAL)->values();
    }

    public function onGateAllocated(Gate $gate): void
    {
        // not applicable
    }
}
