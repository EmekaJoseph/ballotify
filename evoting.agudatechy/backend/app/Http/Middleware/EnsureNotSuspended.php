<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suspended organisers lose access straight away, even with a valid token.
 * An account whose validity period has run out stays signed in but can only load
 * its own profile (to show the locked screen) and sign out, until the admin renews it.
 * Its events are not affected: voting and public results carry on.
 */
class EnsureNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->isSuspended()) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
            return response()->json([
                'message' => 'This account has been suspended. Contact support if you think this is a mistake.',
                'suspended' => true,
            ], 403);
        }

        if ($user && $user->isAccessExpired() && ! self::allowedWhileExpired($request)) {
            return response()->json([
                'message' => 'Your account’s validity period has ended. Contact Agudatechy to renew it.',
                'account_expired' => true,
                'access_expires_at' => $user->access_expires_at,
            ], 403);
        }

        return $next($request);
    }

    private static function allowedWhileExpired(Request $request): bool
    {
        return ($request->isMethod('GET') && $request->is('api/me')) || $request->is('api/auth/logout');
    }
}
