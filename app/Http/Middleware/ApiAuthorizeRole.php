<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiAuthorizeRole
{
    public function handle(Request $request, Closure $next, string $role): Response
    {
        $user = $request->user();
        $authorized = match ($role) {
            'buyer' => $user instanceof User && $user->isBuyer(),
            'seller' => $user instanceof User && $user->isSeller(),
            default => false,
        };

        if (!$authorized) {
            return response()->json([
                'status' => false,
                'message' => 'You are not authorized to access this resource.',
                'errors' => (object) [],
            ], 403);
        }

        return $next($request);
    }
}
