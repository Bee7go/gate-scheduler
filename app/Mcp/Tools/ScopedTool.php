<?php

namespace App\Mcp\Tools;

use App\Http\ApiErrorCode;
use App\Mcp\Concerns\ChecksApiKeyScopes;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * A tool that exists only for keys carrying its scope.
 *
 * The scope is declared once: it gates registration (so an out-of-scope tool
 * is absent from tools/list and unreachable through tools/call) and backs the
 * in-handle guard, which stays as a second line of defense for any caller
 * that reaches handle() directly.
 */
abstract class ScopedTool extends Tool
{
    use ChecksApiKeyScopes;

    /**
     * The API-key scope this tool requires.
     */
    abstract protected function scope(): string;

    public function shouldRegister(): bool
    {
        return $this->allowsScope($this->scope());
    }

    /**
     * The error to return when the caller's key lacks the scope, or null.
     */
    protected function denied(): ?Response
    {
        return $this->allowsScope($this->scope())
            ? null
            : $this->insufficientScope($this->scope());
    }

    /**
     * Validate tool arguments with the REST rules, failing with the same
     * stable error code the REST endpoints use.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function validated(Request $request, array $rules): array
    {
        try {
            return $request->validate($rules);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                'arguments' => ApiErrorCode::ValidationFailed->value.': '.implode(' ', Arr::flatten($exception->errors())),
            ]);
        }
    }
}
