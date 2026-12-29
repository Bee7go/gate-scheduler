<?php

namespace Tests\Feature\Services;

use App\Models\Flight;
use App\Services\Flights\FlightFetchResult;
use App\Services\Flights\OpenSkyAuthService;
use App\Services\Flights\OpenSkyCircuitBreaker;
use App\Services\Flights\OpenSkyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Feature tests for OpenSkyService flight fetching, persistence, retries,
 * fallback behavior, and circuit-breaker integration.
 */
class OpenSkyServiceFetchFlightsTest extends TestCase
{
    use RefreshDatabase;

    private const FALLBACK_KEY = 'opensky.flights.EHAM.arrival.last_success';

    /**
     * Prepare service dependencies and ensure test cache state is isolated.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new OpenSkyService;
        Cache::flush();
    }

    /**
     * Ensure fetching flights returns expected payload and issues both auth and
     * flights API requests.
     */
    public function test_fetch_flights_returns_json_and_sends_token_and_flights_requests_with_expected_params(): void
    {
        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response([
                ['icao24' => 'abc123', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
            ], 200),
        ]);

        $data = $this->service->fetchFlights('EHAM', 'arrival');

        // verify returns expected JSON shape
        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('abc123', $data[0]['icao24']);

        // exactly 2 requests were sent (token + flights)
        Http::assertSentCount(2);

        $recordedUrls = collect(Http::recorded())->map(fn ($pair) => $pair[0]->url());

        $this->assertTrue(
            $recordedUrls->contains(fn ($u) => str_contains($u, 'opensky-network.org/api/flights/arrival')),
            'Expected an arrival flights request to be sent. Recorded: '.$recordedUrls->implode(', ')
        );
    }

    /**
     * Ensure storeFlights performs upsert semantics and does not create duplicate
     * rows when the same visit (aircraft, airport, direction, firstSeen) recurs.
     */
    public function test_store_flights_does_not_insert_duplicates_for_existing_flights(): void
    {
        // create a flight
        $f1 = Flight::factory()->create();

        $payload = [
            [
                'icao24' => $f1->icao24,
                'firstSeen' => $f1->first_seen_at->getTimestamp(),
                'lastSeen' => now()->timestamp,
            ],
            [
                'icao24' => 'new123',
                'firstSeen' => now()->subHour()->timestamp,
                'lastSeen' => now()->timestamp,
            ],
        ];

        // try to store the new flights
        $this->service->storeFlights($payload, $f1->airport_icao, $f1->direction);

        // in db we should have two flights (the old one and the new one)
        $this->assertSame(2, Flight::query()->count());

        $this->assertDatabaseHas('flights', [
            'icao24' => $f1->icao24,
            'airport_icao' => $f1->airport_icao,
            'direction' => $f1->direction,
        ]);
    }

    public function test_access_token_requires_complete_configuration(): void
    {
        config()->set('services.opensky.token_url', null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OpenSky credentials are not configured.');

        app(OpenSkyAuthService::class)->getAccessToken();
    }

    /**
     * Ensure rate-limited responses are retried and a later successful response
     * is returned to the caller.
     */
    public function test_fetch_flights_retries_after_rate_limit_and_succeeds(): void
    {
        config()->set('services.opensky.fetch_max_attempts', 2);
        config()->set('services.opensky.fetch_retry_base_delay_ms', 1);

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::sequence()
                ->push(['error' => 'too many requests'], 429)
                ->push([
                    ['icao24' => 'retry-ok', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
                ], 200),
        ]);

        $data = $this->service->fetchFlights('EHAM', 'arrival');

        $this->assertIsArray($data);
        $this->assertSame('retry-ok', $data[0]['icao24']);
        Http::assertSentCount(3);
    }

    /**
     * Ensure cached fallback data is returned when retryable API failures persist
     * after all configured retry attempts.
     */
    public function test_fetch_flights_uses_cached_fallback_when_api_fails_after_retries(): void
    {
        config()->set('services.opensky.fetch_max_attempts', 2);
        config()->set('services.opensky.fetch_retry_base_delay_ms', 1);

        $cachedPayload = [
            ['icao24' => 'cached123', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
        ];
        Cache::put(self::FALLBACK_KEY, $cachedPayload, now()->addMinutes(5));

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response(['error' => 'service unavailable'], 503),
        ]);

        $data = $this->service->fetchFlights('EHAM', 'arrival');

        $this->assertSame($cachedPayload, $data);
        Http::assertSentCount(3);
    }

    public function test_fetch_flights_with_status_reports_fallback_source(): void
    {
        config()->set('services.opensky.fetch_max_attempts', 1);
        $cachedPayload = [
            ['icao24' => 'cached-status', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
        ];
        Cache::put(self::FALLBACK_KEY, $cachedPayload, now()->addMinutes(5));

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response(['error' => 'unavailable'], 503),
        ]);

        $result = $this->service->fetchFlightsWithStatus('EHAM', 'arrival');

        $this->assertSame('fallback', $result->source);
        $this->assertSame('request_failed_after_retries', $result->reason);
        $this->assertSame($cachedPayload, $result->flights);
    }

    /**
     * Ensure malformed successful responses are rejected and replaced with cached
     * fallback payloads.
     */
    public function test_fetch_flights_uses_cached_fallback_when_payload_is_malformed(): void
    {
        $cachedPayload = [
            ['icao24' => 'cached-malformed', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
        ];
        Cache::put(self::FALLBACK_KEY, $cachedPayload, now()->addMinutes(5));

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response(['not' => 'a-list'], 200),
        ]);

        $data = $this->service->fetchFlights('EHAM', 'arrival');

        $this->assertSame($cachedPayload, $data);
        Http::assertSentCount(2);
    }

    /**
     * Ensure the circuit breaker opens after threshold failures and prevents
     * subsequent live API flight requests while returning cached fallback data.
     */
    public function test_circuit_breaker_opens_after_threshold_failures(): void
    {
        config()->set('services.opensky.breaker_failure_threshold', 1);
        config()->set('services.opensky.breaker_failure_window_seconds', 120);
        config()->set('services.opensky.breaker_cooldown_seconds', 60);
        config()->set('services.opensky.fetch_max_attempts', 1);

        $cachedPayload = [
            ['icao24' => 'cached-breaker', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200],
        ];
        Cache::put(self::FALLBACK_KEY, $cachedPayload, now()->addMinutes(5));

        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response(['error' => 'unavailable'], 500),
        ]);

        // Trigger circuit opening
        $data = $this->service->fetchFlights('EHAM', 'arrival');
        $this->assertSame($cachedPayload, $data);
        Http::assertSentCount(2);

        // Verify circuit is open by checking that next call uses cached fallback without API call
        Http::spy();
        $data = $this->service->fetchFlights('EHAM', 'arrival');
        $this->assertSame($cachedPayload, $data);

        // No flights endpoint request should be made (breaker is open)
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/flights/arrival'));
    }

    /**
     * OpenSky answers "no flights in this interval" with a 404 instead of an
     * empty 200. That is a successful, live answer — not an API failure.
     */
    public function test_404_means_no_flights_in_interval_not_a_failure(): void
    {
        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 'fake-token'], 200),
            'https://opensky-network.org/api/flights/arrival*' => Http::response([], 404),
        ]);

        $result = $this->service->fetchFlightsWithStatus('EHAM', 'arrival');

        $this->assertTrue($result->isAvailable());
        $this->assertSame(FlightFetchResult::SOURCE_LIVE, $result->source);
        $this->assertSame([], $result->flights);

        // A quiet interval is a successful answer: no retries, breaker stays closed.
        Http::assertSentCount(2);
        $this->assertSame('closed', (new OpenSkyCircuitBreaker)->state('EHAM', 'arrival'));

        // The empty payload becomes the cached fallback for later degraded runs.
        $this->assertSame([], Cache::get(self::FALLBACK_KEY));
    }

    public function test_a_rejected_token_is_refreshed_and_the_fetch_retried(): void
    {
        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'stale-token', 'expires_in' => 1800])
                ->push(['access_token' => 'fresh-token', 'expires_in' => 1800]),
            'https://opensky-network.org/api/flights/arrival*' => Http::sequence()
                ->push(['error' => 'unauthorized'], 401)
                ->push([['icao24' => 'abc123', 'firstSeen' => 1736510400, 'lastSeen' => 1736512200]]),
        ]);

        $result = $this->service->fetchFlightsWithStatus('EHAM', 'arrival');

        $this->assertTrue($result->isAvailable());
        $this->assertSame(FlightFetchResult::SOURCE_LIVE, $result->source);
        $this->assertCount(1, $result->flights);

        // The 401 bought exactly one fresh token, and the retry carried it.
        $requests = collect(Http::recorded());
        $this->assertSame(2, $requests->filter(fn ($pair) => str_contains($pair[0]->url(), 'oauth/token'))->count());
        $lastFlightsRequest = $requests->last(fn ($pair) => str_contains($pair[0]->url(), 'flights/arrival'))[0];
        $this->assertSame('Bearer fresh-token', $lastFlightsRequest->header('Authorization')[0]);
    }

    public function test_a_second_401_fails_without_refreshing_again(): void
    {
        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::sequence()
                ->push(['access_token' => 'stale-token'])
                ->push(['access_token' => 'fresh-token']),
            'https://opensky-network.org/api/flights/arrival*' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $result = $this->service->fetchFlightsWithStatus('EHAM', 'arrival');

        $this->assertFalse($result->isAvailable());
        $this->assertSame('non_retryable_error', $result->reason);

        // One refresh, no loop: exactly two token requests in total.
        $this->assertSame(
            2,
            collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'oauth/token'))->count(),
        );
    }

    public function test_the_token_cache_honors_the_tokens_own_lifetime(): void
    {
        Http::fake([
            'https://auth.opensky.test/oauth/token' => Http::response(['access_token' => 't1', 'expires_in' => 120]),
        ]);

        $auth = new OpenSkyAuthService;
        $auth->getAccessToken();
        $auth->getAccessToken();

        // Cached for expires_in minus the safety margin (60s), not a fixed 55 minutes.
        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $auth->getAccessToken();

        Http::assertSentCount(2);
    }

    public function test_a_returning_aircraft_becomes_a_new_flight_visit(): void
    {
        $firstVisit = 1736510400;  // 2025-01-10 12:00
        $secondVisit = 1736596800; // 2025-01-11 12:00

        $this->service->storeFlights(
            [['icao24' => 'abc123', 'firstSeen' => $firstVisit, 'lastSeen' => $firstVisit + 600]],
            'EHAM', 'arrival',
        );
        $this->service->storeFlights(
            [['icao24' => 'abc123', 'firstSeen' => $secondVisit, 'lastSeen' => $secondVisit + 600]],
            'EHAM', 'arrival',
        );

        // Same aircraft, new visit: a second row, allocatable on its own.
        $this->assertSame(2, Flight::count());

        // A re-sync of the same visit only refreshes last_seen_at.
        $this->service->storeFlights(
            [['icao24' => 'abc123', 'firstSeen' => $secondVisit, 'lastSeen' => $secondVisit + 1200]],
            'EHAM', 'arrival',
        );

        $this->assertSame(2, Flight::count());
        $this->assertSame(
            $secondVisit + 1200,
            Flight::where('first_seen_at', date('Y-m-d H:i:s', $secondVisit))->first()->last_seen_at->getTimestamp(),
        );
    }
}
