<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ServesDocumentationFile;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Uri('gate-scheduler://docs/api.md')]
#[MimeType('text/markdown')]
#[Name('api-guide')]
class ApiGuideResource extends Resource
{
    use ServesDocumentationFile;

    protected string $description = 'The human-written API guide: authentication, scopes, rate limits, idempotency, error codes, and per-endpoint examples.';

    public function handle(Request $request): Response
    {
        return $this->documentation('docs/API.md');
    }
}
