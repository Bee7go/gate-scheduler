<?php

namespace App\Mcp\Concerns;

use App\Http\ApiErrorCode;
use Laravel\Mcp\Response;

/**
 * Serves a documentation file from the repository as a resource, to keys that
 * may read the API it documents.
 */
trait ServesDocumentationFile
{
    use ChecksApiKeyScopes;

    public function shouldRegister(): bool
    {
        return $this->allowsScope('read');
    }

    protected function documentation(string $relativePath): Response
    {
        // Second line of defense, mirroring ScopedTool: registration already
        // hides the resource, but a path that skips the registry still may
        // not read the docs without the scope that covers them.
        if (! $this->allowsScope('read')) {
            return $this->insufficientScope('read');
        }

        $path = base_path($relativePath);

        // Generated (openapi.json) or hand-written (API.md), both committed —
        // but a deploy that prunes docs/ should say so, not raise a TypeError
        // on file_get_contents() returning false.
        if (! is_readable($path)) {
            return Response::error(sprintf(
                '%s: [%s] is not available in this deployment.',
                ApiErrorCode::NotFound->value,
                $relativePath,
            ));
        }

        return Response::text((string) file_get_contents($path));
    }
}
