<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Laravel analog of DRF's obtain_auth_token endpoint.
 *
 * POST /api/auth-token  { "username": "...", "password": "..." }
 *   → 200 { "token": "<plain-text-sanctum-token>" }
 *
 * Returns the Sanctum personal access token plaintext exactly once, the
 * same ergonomic contract DRF's obtain_auth_token provides.
 */
class AuthTokenController extends Controller
{
	public function __invoke(Request $request): JsonResponse
	{
		$credentials = $request->validate([
			'username' => ['required', 'string'],
			'password' => ['required', 'string'],
		]);

		/** @var User|null $user */
		$user = User::query()->where('username', $credentials['username'])->first();

		if (! $user || ! Hash::check($credentials['password'], $user->password)) {
			throw ValidationException::withMessages([
				'username' => ['Invalid credentials.'],
			]);
		}

		// Revoke any existing api-token before minting a new one.
		// Without this, every login appends a new row to personal_access_tokens
		// and old tokens remain valid indefinitely — a token-accumulation /
		// token-leakage risk. Revoking by name (not globally) preserves any
		// tokens issued under a different name (e.g. a mobile device token).
		$user->tokens()->where('name', 'api-token')->delete();

		$token = $user->createToken('api-token')->plainTextToken;

		return response()->json(['token' => $token]);
	}
}
