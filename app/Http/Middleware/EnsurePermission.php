<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allows the request only when the logged in staff member has the given permission.
 *
 * Usage on a route: ->middleware('permission:menu.edit')
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->hasPermission($permission)) {
            abort(403, 'You do not have permission to do this.');
        }

        return $next($request);
    }
}
