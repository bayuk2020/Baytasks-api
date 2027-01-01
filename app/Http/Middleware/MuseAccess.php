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
        // Jalur proxy same-origin dari Worker BayTasks: email hanya dipercaya
        // bila JWT Cloudflare Access (aplikasi baytasks) valid tanda tangannya.
        $jwtEmail = self::emailFromAccessJwt((string) $request->header('X-BayTasks-Access-Jwt', ''));
        if ($jwtEmail !== null) {
            $email = $jwtEmail;
        }
        if ($request->routeIs('muse.owner.*') || $jwtEmail !== null) {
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

    private static function emailFromAccessJwt(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $decode = fn (string $v) => json_decode(base64_decode(strtr($v, '-_', '+/')), true);
        $header = $decode($parts[0]);
        $payload = $decode($parts[1]);
        if (! is_array($header) || ! is_array($payload) || ($header['alg'] ?? '') !== 'RS256') {
            return null;
        }
        $aud = $payload['aud'] ?? [];
        $aud = is_array($aud) ? $aud : [$aud];
        if (! in_array('bcf982e65e3598d30250aa1ee39f1bf62496e0efadf0210e50ab583bed388f59', $aud, true)
            || ($payload['exp'] ?? 0) < time()
            || ! isset($payload['email'])) {
            return null;
        }
        $certs = \Illuminate\Support\Facades\Cache::remember('cf-access-certs', 3600, function () {
            $json = @file_get_contents('https://noisy-cherry-b8a0.cloudflareaccess.com/cdn-cgi/access/certs');

            return $json ? json_decode($json, true) : null;
        });
        foreach (($certs['public_certs'] ?? []) as $key) {
            if (($key['kid'] ?? '') !== ($header['kid'] ?? '') || empty($key['cert'])) {
                continue;
            }
            $signature = base64_decode(strtr($parts[2], '-_', '+/'));
            if (openssl_verify($parts[0].'.'.$parts[1], $signature, $key['cert'], OPENSSL_ALGO_SHA256) === 1) {
                return strtolower(trim((string) $payload['email']));
            }
        }

        return null;
    }
}
