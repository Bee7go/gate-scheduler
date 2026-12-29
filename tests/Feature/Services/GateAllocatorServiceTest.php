<?php

namespace Tests\Feature\Services;

use App\Models\Flight;
use App\Models\Gate;
use App\Models\GateAllocation;
use App\Models\GateUnavailability;
use App\Services\GateAllocation\GateAllocatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GateAllocatorServiceTest extends TestCase
{
    use RefreshDatabase;

    private GateAllocatorService $service;

    protected function setUp(): void
    {
        parent::setUp();
        // The fixtures use fixed 2025-01-10 datetimes; the allocator skips
        // flights older than the staleness cutoff, so the clock is frozen
        // the same day to keep them allocatable.
        Carbon::setTestNow(Carbon::parse('2025-01-10 08:00:00'));
        $this->service = app(GateAllocatorService::class);
    }

    public function test_assigns_flight_to_first_available_gate_skipping_unavailable_gate(): void
    {
        // create 2 gates, one is under maintenance
        $g1 = Gate::factory()->create();
        $g2 = Gate::factory()->create();

        GateUnavailability::factory()
            ->withinPeriod('2025-01-10 00:00:00', '2025-01-11 23:59:59', $g1->id)
            ->create();

        $flight = Flight::factory()->create([
            'first_seen_at' => '2025-01-10 12:00:00',
        ]);

        // the allocation should be made successfully and uses g2
        $result = $this->service->assignUnallocatedFlights();

        $this->assertSame(1, $result['processed']);
        $this->assertSame(1, $result['assigned']);
        $this->assertSame(0, $result['unassigned']);

        $allocation = GateAllocation::where('flight_id', $flight->id)->first();
        $this->assertNotNull($allocation);
        $this->assertSame($g2->id, $allocation->gate_id);

        $from = $flight->first_seen_at;
        $until = (clone $from)->addMinutes((int) config('services.gates.occupation_minutes', 90));

        $this->assertSame($from->format('Y-m-d H:i:s'), $allocation->occupied_from->format('Y-m-d H:i:s'));
        $this->assertSame($until->format('Y-m-d H:i:s'), $allocation->occupied_until->format('Y-m-d H:i:s'));
    }

    public function test_two_overlapping_flights_get_different_gates(): void
    {
        // create 2 gates
        $a1 = Gate::factory()->create();
        $a2 = Gate::factory()->create();

        // create 2 flights that overlap
        $f1 = Flight::factory()->create(['first_seen_at' => '2025-01-10 12:00:00']);
        $f2 = Flight::factory()->create(['first_seen_at' => '2025-01-10 12:10:00']);

        $result = $this->service->assignUnallocatedFlights();

        // check both flights had been allocated on different gates
        $this->assertSame(2, $result['processed']);
        $this->assertSame(2, $result['assigned']);
        $this->assertSame(0, $result['unassigned']);

        $alloc1 = GateAllocation::where('flight_id', $f1->id)->first();
        $alloc2 = GateAllocation::where('flight_id', $f2->id)->first();

        $this->assertNotSame($alloc1->gate_id, $alloc2->gate_id);

        $this->assertContains($alloc1->gate_id, [$a1->id, $a2->id]);
        $this->assertContains($alloc2->gate_id, [$a1->id, $a2->id]);
    }

    public function test_insufficient_gates_leaves_flight_unassigned(): void
    {
        // only one gate available
        $a1 = Gate::factory()->create();

        // create two flights
        $f1 = Flight::factory()->create();
        $f2 = Flight::factory()->create();

        $result = $this->service->assignUnallocatedFlights();

        // two flights had been processed, but only one is allocated
        $this->assertSame(2, $result['processed']);
        $this->assertSame(1, $result['assigned']);
        $this->assertSame(1, $result['unassigned']);

        // check only one allocation is saved in db
        $this->assertSame(1, GateAllocation::query()->count());

        $this->assertNull(GateAllocation::where('flight_id', $f2->id)->first());

        $allocation = GateAllocation::where('flight_id', $f1->id)->first();
        $this->assertNotNull($allocation);
        $this->assertSame($a1->id, $allocation->gate_id);
    }

    public function test_assign_is_idempotent_running_twice_does_not_duplicate_allocations(): void
    {
        $gate = Gate::factory()->create();

        $flight = Flight::factory()->create();

        // the first run assigns the flight
        $resultFirstRun = $this->service->assignUnallocatedFlights();

        $this->assertSame(1, $resultFirstRun['processed']);
        $this->assertSame(1, $resultFirstRun['assigned']);
        $this->assertSame(0, $resultFirstRun['unassigned']);

        $this->assertSame(1, GateAllocation::query()->count());

        $allocation = GateAllocation::where('flight_id', $flight->id)->first();
        $this->assertNotNull($allocation);
        $this->assertSame($gate->id, $allocation->gate_id);

        // the second run should not process the flight again as it has already been allocated
        $resultSecondRun = $this->service->assignUnallocatedFlights();

        $this->assertSame(0, $resultSecondRun['processed']);
        $this->assertSame(0, $resultSecondRun['assigned']);
        $this->assertSame(0, $resultSecondRun['unassigned']);

        $this->assertSame(1, GateAllocation::query()->count());

        // the allocated gate should be the same as before
        $allocation2 = GateAllocation::where('flight_id', $flight->id)->first();
        $this->assertSame($allocation->id, $allocation2->id);
        $this->assertSame($allocation->gate_id, $allocation2->gate_id);
    }

    public function test_assign_unallocated_flights_respects_limit(): void
    {
        // create 3 gates
        Gate::factory()->create();
        Gate::factory()->create();
        Gate::factory()->create();

        // create 3 flights that need to be allocated
        Flight::factory()->create();
        Flight::factory()->create();
        Flight::factory()->create();

        // process flights, set limit 2
        $result = $this->service->assignUnallocatedFlights(limit: 2);

        // only 2 flights should be allocated
        $this->assertSame(2, $result['processed']);
        $this->assertSame(2, $result['assigned']);
        $this->assertSame(0, $result['unassigned']);

        $this->assertSame(2, GateAllocation::query()->count());
    }

    public function test_multiple_flights_can_be_allocated_to_same_gate_without_overlap(): void
    {
        // create just one gate
        Gate::factory()->create();

        $base = now()->startOfHour();

        Flight::factory()->create([
            'first_seen_at' => $base,
        ]);

        Flight::factory()->create([
            'first_seen_at' => $base->copy()->addHours(2),
        ]);

        Flight::factory()->create([
            'first_seen_at' => $base->copy()->addHours(4),
        ]);

        $stats = $this->service->assignUnallocatedFlights(10);

        // assert all flights allocated
        $this->assertEquals(3, $stats['assigned']);
        $this->assertDatabaseCount('gate_allocations', 3);

        // ensure all allocations are on same gate
        $this->assertEquals(
            1,
            GateAllocation::distinct('gate_id')->count('gate_id')
        );

        // verify intervals do NOT overlap
        $allocations = GateAllocation::orderBy('occupied_from')->get();

        for ($i = 0; $i < $allocations->count() - 1; $i++) {

            $current = $allocations[$i];
            $next = $allocations[$i + 1];

            $this->assertTrue(
                $current->occupied_until <= $next->occupied_from,
                'Gate allocations overlap!'
            );
        }
    }

    public function test_stale_flights_are_skipped_and_do_not_starve_fresh_ones(): void
    {
        Gate::factory()->create();

        // Older than the 24h cutoff: unassignable backlog that used to fill
        // the oldest-first batch and starve everything behind it.
        $stale = Flight::factory()->create([
            'first_seen_at' => now()->subDays(3),
        ]);
        $fresh = Flight::factory()->create([
            'first_seen_at' => now()->subHour(),
        ]);

        // A batch of 1 proves the ordering: without the cutoff, the stale
        // flight would consume the whole batch and the fresh one would wait.
        $stats = $this->service->assignUnallocatedFlights(1);

        $this->assertSame(1, $stats['processed']);
        $this->assertSame(1, $stats['assigned']);
        $this->assertSame(1, $stats['skipped_stale']);
        $this->assertDatabaseHas('gate_allocations', ['flight_id' => $fresh->id]);
        $this->assertDatabaseMissing('gate_allocations', ['flight_id' => $stale->id]);
    }

    public function test_never_attempted_flights_are_considered_before_blocked_ones(): void
    {
        Gate::factory()->create();

        // An older flight the allocator has already tried and failed to place.
        $blocked = Flight::factory()->create(['first_seen_at' => now()->subHours(3)]);
        $blocked->forceFill(['allocation_attempted_at' => now()->subMinutes(2)])->save();

        $fresh = Flight::factory()->create(['first_seen_at' => now()->subMinutes(5)]);

        $stats = $this->service->assignUnallocatedFlights(1);

        // The batch of 1 goes to the fresh flight, not the blocked veteran.
        $this->assertSame(1, $stats['processed']);
        $this->assertDatabaseHas('gate_allocations', ['flight_id' => $fresh->id]);
        $this->assertDatabaseMissing('gate_allocations', ['flight_id' => $blocked->id]);
    }

    public function test_blocked_flights_rotate_through_the_batch_instead_of_monopolizing_it(): void
    {
        // No gates: every attempt fails, so without rotation the same oldest
        // flight would fill a batch of 1 on every run.
        $older = Flight::factory()->create(['first_seen_at' => now()->subHours(2)]);
        $newer = Flight::factory()->create(['first_seen_at' => now()->subHour()]);

        $this->service->assignUnallocatedFlights(1);

        $this->assertNotNull($older->fresh()->allocation_attempted_at);
        $this->assertNull($newer->fresh()->allocation_attempted_at);

        $this->service->assignUnallocatedFlights(1);

        // The second run considered the other flight, not the first again.
        $this->assertNotNull($newer->fresh()->allocation_attempted_at);
    }
}
