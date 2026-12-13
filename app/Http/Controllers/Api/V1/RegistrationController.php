<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiErrorCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterUserRequest;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

#[Group('Authentication', description: 'Create an account and obtain a Bearer token for API-key management.', weight: 0)]
class RegistrationController extends Controller
{
    /**
     * Register
     *
     * Create a new user account. Log in afterwards to obtain a Bearer token.
     */
    public function store(RegisterUserRequest $request): JsonResponse
    {
        if (! config('services.auth.registration_enabled')) {
            // The endpoint is withdrawn on this server (REGISTRATION_ENABLED);
            // operators create accounts with `php artisan app:create-user`.
            return response()->json([
                'code' => ApiErrorCode::NotFound->value,
                'message' => 'Registration is disabled on this server.',
            ], 404);
        }

        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => strtolower($validated['email']),
            'password' => Hash::make($validated['password']),
        ]);

        return response()->json([
            'data' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'created_at' => $user->created_at?->toJSON(),
            ],
        ], 201);
    }
}
