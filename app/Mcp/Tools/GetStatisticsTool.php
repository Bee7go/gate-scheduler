<?php

namespace App\Mcp\Tools;

use App\Http\ApiErrorCode;
use App\Http\Requests\Api\V1\StatisticsRequest;
use App\Services\Statistics\StatisticsService;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Name('get-statistics')]
class GetStatisticsTool extends ScopedTool
{
    protected string $description = 'Period-scoped KPIs for dashboards: gate utilization, allocation rates, peak hour and day, top gates, unavailability summaries. The period may span at most 92 days. Requires the read scope.';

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
            'from' => $schema->string()->description('Period start (inclusive), ISO 8601, e.g. 2026-01-01T00:00:00Z.')->required(),
            'to' => $schema->string()->description('Period end (exclusive), after from, at most 92 days later.')->required(),
        ];
    }

    public function handle(Request $request, StatisticsService $statistics): Response|ResponseFactory
    {
        if ($denied = $this->denied()) {
            return $denied;
        }

        $validated = $this->validated($request, [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
        ]);

        $from = Carbon::parse($validated['from']);
        $to = Carbon::parse($validated['to']);

        // The REST endpoint's cap, from its request class: peak detection
        // scans the period hour by hour, so the range has to stay bounded.
        if ($from->diffInDays($to) > StatisticsRequest::MAX_RANGE_DAYS) {
            return Response::error(sprintf(
                '%s: The period may not exceed %d days.',
                ApiErrorCode::ValidationFailed->value,
                StatisticsRequest::MAX_RANGE_DAYS,
            ));
        }

        return Response::structured(['data' => $statistics->generate($from, $to)]);
    }
}
