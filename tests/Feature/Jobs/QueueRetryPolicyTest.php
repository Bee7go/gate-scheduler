<?php

namespace Tests\Feature\Jobs;

use App\Jobs\GenerateGateAllocationReportJob;
use App\Jobs\SyncFlightsJob;
use App\Models\Gate;
use App\Services\Flights\FlightSyncService;
use App\Services\Flights\OpenSkyCircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class QueueRetryPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_flights_command_dispatches_retryable_job(): void
    {
        Queue::fake();

        $this->artisan('app:sync-flights')->assertExitCode(0);

        Queue::assertPushed(SyncFlightsJob::class, function (SyncFlightsJob $job) {
            return $job->tries === 3 && $job->trigger === 'command';
        });
    }

    public function test_gate_report_command_dispatches_retryable_job(): void
    {
        Queue::fake();

        $this->artisan('app:gate-allocation-report')->assertExitCode(0);

        Queue::assertPushed(GenerateGateAllocationReportJob::class, function (GenerateGateAllocationReportJob $job) {
            return $job->tries === 3;
        });
    }

    public function test_sync_flights_job_fetches_and_allocates_when_processed(): void
    {
        // The faked flights are first seen 2025-01-10 12:00; the allocator
        // skips flights older than its staleness cutoff, so freeze the clock.
        Carbon::setTestNow(Carbon::parse('2025-01-10 13:00:00'));

        Gate::factory()->count(2)->create();

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response([
                ['icao24' => 'TEST123', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
            ], 200),
            'https://opensky-network.org/api/flights/departure*' => Http::response([
                ['icao24' => 'TEST456', 'firstSeen' => 1736511000, 'lastSeen' => 1736512800],
            ], 200),
        ]);

        $job = new SyncFlightsJob;
        $job->handle(app(FlightSyncService::class));

        $this->assertDatabaseHas('flights', ['icao24' => 'TEST123']);
        $this->assertDatabaseHas('flights', ['icao24' => 'TEST456']);
        $this->assertDatabaseCount('gate_allocations', 2);
    }

    public function test_job_retry_configuration_is_bounded(): void
    {
        $syncJob = new SyncFlightsJob;
        $reportJob = new GenerateGateAllocationReportJob;

        $this->assertSame(3, $syncJob->tries);
        $this->assertSame(120, $syncJob->timeout);
        $this->assertSame([30, 120], $syncJob->backoff);

        $this->assertSame(3, $reportJob->tries);
        $this->assertSame(120, $reportJob->timeout);
        $this->assertSame([30, 120], $reportJob->backoff);
    }

    public function test_sync_flights_job_skips_when_a_sync_is_already_running(): void
    {
        Log::shouldReceive('info')
            ->once()
            ->with('queue.job.sync_flights.skipped', ['reason' => 'sync_already_in_progress']);

        $lock = Cache::lock(FlightSyncService::LOCK_KEY, FlightSyncService::LOCK_SECONDS);
        $this->assertTrue($lock->get());

        try {
            // Losing the race is a skip, not a failure: nothing throws,
            // no run row is written, and the job completes successfully.
            (new SyncFlightsJob)->handle(app(FlightSyncService::class));
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('sync_runs', 0);
    }

    public function test_sync_lock_durations_keep_their_pecking_order(): void
    {
        $job = new SyncFlightsJob;

        // The lock may never expire under a legally running job...
        $this->assertLessThan(FlightSyncService::LOCK_SECONDS, $job->timeout);

        // ...and a run outliving its lock gets a full extra lock-lifetime of
        // grace before reconciliation declares it abandoned.
        $this->assertLessThan(FlightSyncService::STALE_AFTER_SECONDS, FlightSyncService::LOCK_SECONDS);
    }

    public function test_sync_flights_job_logs_failure(): void
    {
        Log::shouldReceive('error')
            ->once()
            ->with('queue.job.sync_flights.failed', Mockery::on(function (array $context): bool {
                return ($context['message'] ?? null) === 'OpenSky API timeout';
            }));

        $job = new SyncFlightsJob;
        $exception = new \Exception('OpenSky API timeout');

        $job->failed($exception);
    }

    public function test_job_skips_live_flight_calls_when_circuit_is_open(): void
    {
        config()->set('services.opensky.breaker_failure_threshold', 1);

        $breaker = new OpenSkyCircuitBreaker;
        $breaker->recordFailure('EHAM', 'arrival');
        $breaker->recordFailure('EHAM', 'departure');

        Gate::factory()->count(2)->create();

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response([], 200),
            'https://opensky-network.org/api/flights/departure*' => Http::response([], 200),
        ]);

        $start = microtime(true);

        $job = new SyncFlightsJob;
        $job->handle(app(FlightSyncService::class));

        $durationSeconds = microtime(true) - $start;

        $this->assertLessThan(1, $durationSeconds);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/flights/'));
    }

    public function test_scheduler_lists_sync_and_report_jobs(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('App\\Jobs\\SyncFlightsJob')
            ->expectsOutputToContain('App\\Jobs\\GenerateGateAllocationReportJob')
            ->expectsOutputToContain('queue:prune-failed --hours=336')
            ->assertExitCode(0);
    }

    public function test_job_is_recorded_in_failed_jobs_table_when_worker_attempt_limit_is_reached(): void
    {
        config()->set('queue.default', 'database');

        $mock = Mockery::mock(FlightSyncService::class);
        $mock->shouldReceive('sync')->once()->andThrow(new \RuntimeException('boom'));
        $this->app->instance(FlightSyncService::class, $mock);

        $job = new SyncFlightsJob;
        $job->tries = 1;
        dispatch($job);

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertExitCode(0);

        $this->assertDatabaseCount('failed_jobs', 1);
    }
}
