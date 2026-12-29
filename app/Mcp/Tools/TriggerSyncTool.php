<?php

namespace App\Mcp\Tools;

use App\Exceptions\SyncInProgressException;
use App\Http\ApiErrorCode;
use App\Services\Flights\FlightSyncService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
#[Name('trigger-sync')]
class TriggerSyncTool extends ScopedTool
{
    /**
     * The REST endpoint's own limit (throttle:sync-now): one sync per two
     * minutes per credential. Route middleware cannot single out one tool on
     * a shared transport, so the tool enforces it — without this, the generic
     * per-key limit would allow a sync a second, each one an in-process
     * OpenSky fetch.
     */
    public const PER_SECONDS = 120;

    protected string $description = 'Run a flight sync now (fetches live OpenSky data in-process) and return its summary. Limited to one sync every two minutes per key; a sync already in progress returns an error. Requires the sync scope.';

    protected function scope(): string
    {
        return 'sync';
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, FlightSyncService $flightSync): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        // The SAME bucket the REST route's throttle:sync-now uses, so one
        // credential gets one sync per window across both transports.
        // ThrottleRequests stores a named limiter at md5(name.key) — the
        // derivation is pinned by a cross-transport test. The operator-run
        // stdio transport gets its own bucket under the 'local' key.
        $limiterKey = md5('sync-now'.'sync-now:'.($this->apiKey()?->id ?? 'local'));

        if (RateLimiter::tooManyAttempts($limiterKey, 1)) {
            return Response::error(sprintf(
                '%s: Only one sync every two minutes per key. Retry in %d seconds.',
                ApiErrorCode::RateLimited->value,
                RateLimiter::availableIn($limiterKey),
            ));
        }

        RateLimiter::hit($limiterKey, self::PER_SECONDS);

        try {
            $summary = $flightSync->sync('manual');
        } catch (SyncInProgressException $exception) {
            return Response::error(ApiErrorCode::SyncInProgress->value.': '.$exception->getMessage());
        }

        return Response::structured(['data' => $summary]);
    }
}
