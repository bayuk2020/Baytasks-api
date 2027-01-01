<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MuseAccess
{
    private const OWNER_EMAILS = ['bayuk2020@gmail.com', 'bayuk2020@unimus.ac.id'];

    public function handle(Request $request, Closure $next)
    {
        if (! $request->routeIs('muse.*')) {
            abort_if(str_contains(strtolower($request->header('Authorization', '')), 'muse_'), 403);

            return $next($request);
        }

        $request->headers->set('Accept', 'application/json');

        // Bayu pemilik sistem: identitasnya dari Cloudflare Access, tanpa token.
        // Header ini hanya dipercaya di route owner/* yang dilindungi aplikasi
        // Cloudflare Access khusus email Bayu (bukan route bypass PIC).
        $email = strtolower(trim((string) $request->header('Cf-Access-Authenticated-User-Email', '')));
        // Jalur proxy same-origin dari Worker BayTasks: email diteruskan hanya
        // bila secret proxy cocok, jadi header ini tidak bisa dipalsukan publik.
        $proxySecret = (string) env('BAYTASKS_OWNER_PROXY_SECRET', '');
        if ($proxySecret !== '' && hash_equals($proxySecret, (string) $request->header('X-BayTasks-Proxy-Secret', ''))) {
            $email = strtolower(trim((string) $request->header('X-BayTasks-Owner-Email', '')));
        }
        if ($request->routeIs('muse.owner.*')) {
            abort_unless(in_array($email, self::OWNER_EMAILS, true), 401);
            $owner = new ApiToken();
            $owner->forceFill([
                'id' => 0,
                'owner' => 'bayu',
                'scope' => ApiToken::permissions('bayu'),
            ]);
            $request->attributes->set('muse', $owner);

            return $next($request)->header('Cache-Control', 'private, no-store');
        }

        abort_unless(preg_match('/^Bearer (muse_[a-f0-9]{64})$/iD', $request->header('Authorization', ''), $m), 401);
        $token = ApiToken::where('token_hash', hash('sha256', $m[1]))
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($token && $token->owner !== 'bayu' && ApiToken::permissions($token->owner), 401);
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
