<?php

namespace App\Mcp\Concerns;

use App\Http\ApiErrorCode;
use App\Models\ApiKey;
use Laravel\Mcp\Response;

trait ChecksApiKeyScopes
{
    /**
     * Container flag bound while one of the stdio MCP commands is running.
     */
    public const LOCAL_TRANSPORT = 'mcp.local-transport';

    /**
     * The API key the HTTP transport authenticated with (set by the
     * auth.apikey middleware), or null when there is none on the request.
     */
    protected function apiKey(): ?ApiKey
    {
        $key = app('request')->attributes->get('apiKey');

        return $key instanceof ApiKey ? $key : null;
    }

    /**
     * Over HTTP the key's scopes decide, exactly as they do on the REST
     * endpoints. The stdio transport is operator-run and unscoped — but that
     * is granted to the console, never inferred from a missing key: a request
     * that reaches a tool without one is a misconfiguration, and like the
     * rate limiters this fails closed rather than opening every tool.
     */
    protected function allowsScope(string $scope): bool
    {
        $key = $this->apiKey();

        if ($key !== null) {
            return $key->allows($scope);
        }

        return $this->runningLocally();
    }

    /**
     * Whether this call arrived on the operator-run stdio transport. The flag
     * is bound only while an mcp:start/mcp:inspector command runs (see
     * AppServiceProvider) — PHP_SAPI alone would also match Octane and queue
     * workers, where a missing key must keep failing closed. A seam, so the
     * branch can be exercised from the test suite.
     */
    protected function runningLocally(): bool
    {
        return app()->bound(self::LOCAL_TRANSPORT);
    }

    protected function insufficientScope(string $scope): Response
    {
        return Response::error(sprintf(
            '%s: This API key is missing the required scope [%s].',
            ApiErrorCode::InsufficientScope->value,
            $scope,
        ));
    }
}
