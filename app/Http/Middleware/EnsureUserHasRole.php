<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the request through only for a signed-in user with one of the given
 * roles, e.g. `role.any:owner,staff` on the backoffice routes. Signing up is
 * open to anyone, so being signed in alone must never reach admin data.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || ! $user->hasAnyRole($roles)) {
            abort(403, 'You do not have access to this.');
        }

        return $next($request);
    }
}
