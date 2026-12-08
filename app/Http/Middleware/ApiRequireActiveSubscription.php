<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiRequireActiveSubscription
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()->hasActiveSubscription()) {
            return response()->json([
                'status' => false,
                'message' => 'An active subscription is required to manage products.',
                'errors' => (object) [],
            ], 403);
        }

        return $next($request);
    }
}
