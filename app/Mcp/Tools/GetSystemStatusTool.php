<?php

namespace App\Mcp\Tools;

use App\Models\SyncRun;
use App\Services\Flights\OpenSkyCircuitBreaker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get-system-status')]
class GetSystemStatusTool extends ScopedTool
{
    protected string $description = 'Sync and OpenSky operational status: the latest sync run, its outcome, and the circuit-breaker state. Requires the read scope.';

    protected function scope(): string
    {
        return 'read';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, OpenSkyCircuitBreaker $circuitBreaker): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $airport = config('services.opensky.airport_icao');
        $lastRun = SyncRun::query()->orderByDesc('started_at')->orderByDesc('id')->first();
        $lastSuccessful = SyncRun::query()->where('status', 'completed')->orderByDesc('finished_at')->orderByDesc('id')->first();
        $lastFailed = SyncRun::query()->where('status', 'failed')->orderByDesc('finished_at')->orderByDesc('id')->first();

        return Response::structured([
            'sync' => [
                'last_successful_at' => $lastSuccessful?->finished_at?->toISOString(),
                'last_failed_at' => $lastFailed?->finished_at?->toISOString(),
                'last_run' => $lastRun ? [
                    'status' => $lastRun->status,
                    'trigger' => $lastRun->trigger,
                    'started_at' => $lastRun->started_at?->toISOString(),
                    'finished_at' => $lastRun->finished_at?->toISOString(),
                    'arrivals_source' => $lastRun->arrivals_source,
                    'departures_source' => $lastRun->departures_source,
                    'failure_reason' => $lastRun->failure_reason,
                ] : null,
            ],
            'opensky' => [
                'arrivals' => ['breaker_state' => $circuitBreaker->state($airport, 'arrival')],
                'departures' => ['breaker_state' => $circuitBreaker->state($airport, 'departure')],
            ],
        ]);
    }
}
