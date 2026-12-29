<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ServesDocumentationFile;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Uri('gate-scheduler://openapi.json')]
#[MimeType('application/json')]
#[Name('openapi-spec')]
class OpenApiSpecResource extends Resource
{
    use ServesDocumentationFile;

    protected string $description = 'The OpenAPI 3.1 document for the REST API: every endpoint, parameter, response schema, error code, and header. Generated from the live code.';

    public function handle(Request $request): Response
    {
        return $this->documentation('docs/openapi.json');
    }
}
