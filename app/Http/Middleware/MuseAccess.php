<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MuseAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->routeIs('muse.*')) {
            abort_if(str_contains(strtolower($request->header('Authorization', '')), 'muse_'), 403);

            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');
        abort_unless(preg_match('/^Bearer (muse_[a-f0-9]{64})$/iD', $request->header('Authorization', ''), $m), 401);
        $token = ApiToken::where('token_hash', hash('sha256', $m[1]))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($token && ApiToken::permissions($token->owner), 401);
        $key = 'muse:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, 60)) {
            return response()->json(['message' => 'Too many requests'], 429,
                ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        $token->last_used_at = now();
        $token->save();
        $request->attributes->set('muse', $token);

        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
