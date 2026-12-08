<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();

        if (!$plainTextToken) {
            return response()->json([
                'status' => false,
                'message' => 'A valid bearer token is required.',
                'errors' => (object) [],
            ], 401);
        }

        $token = ApiToken::where('token_hash', hash('sha256', $plainTextToken))->first();
        $user = $token?->tokenable;

        if (!$token || !$user || ($token->expires_at && $token->expires_at->isPast())) {
            $token?->delete();

            return response()->json([
                'status' => false,
                'message' => 'The bearer token is invalid or expired.',
                'errors' => (object) [],
            ], 401);
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $request->attributes->set('api_token', $token);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
