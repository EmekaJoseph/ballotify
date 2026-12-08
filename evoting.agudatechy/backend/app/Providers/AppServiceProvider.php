<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // See config/app.php: the proxies whose forwarded client IP is believed.
        if ($proxies = trim((string) config('app.trusted_proxies'))) {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // Login / signup: slow down credential stuffing.
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Code entry and vote submission. A whole hall can share one IP address (venue
        // Wi-Fi, or a mobile network), so the per-IP ceiling is high: it only stops floods.
        // Guessing is stopped separately by App\Support\CodeGuard, which counts WRONG codes
        // only; and each single code gets its own small limit (scripts hammering one ballot).
        RateLimiter::for('voting', function (Request $request) {
            $token = (string) $request->route('token');
            $limits = [Limit::perMinute(1200)->by('ip|' . $request->ip() . '|' . $token)];
            $code = $request->input('code');
            if (is_string($code) && $code !== '') {
                $limits[] = Limit::perMinute(10)->by('code|' . $token . '|' . sha1(\App\Http\Controllers\Api\VoterController::normalizeCode($code)));
            }
            return $limits;
        });

        // Public pages: ballot, live results, nominations. A whole hall can share one IP address
        // (church Wi-Fi, or a mobile network): 300+ people opening the ballot and watching results
        // at once must fit, so this only stops floods.
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(5000)->by($request->ip()));

        // Candidate photos: one request per photo per voter (a 300-person hall with 10 candidates
        // is 3,000 in the first minute). Harmless to serve and cached by browsers, so the ceiling is high.
        RateLimiter::for('photos', fn (Request $request) => Limit::perMinute(20000)->by($request->ip()));

        // Floor elections: every phone in the hall checks the meeting state every few seconds
        // (more often when live updates are off), often over one shared Wi-Fi. Cached, so cheap.
        RateLimiter::for('floor', fn (Request $request) => Limit::perMinute(20000)->by($request->ip()));
    }
}
