<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PermissionMiddleware
{
    public function handle(Request $request, Closure $next, string $arg1, ?string $arg2 = null)
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated');
        }

        $role = $user->role?->name;

        if (in_array($role, ['admin', 'manager'], true)) {
            return $next($request);
        }

        if ($arg2 === null) {
            $slug = $arg1;
        } else {
            $slug = "{$arg1}.{$arg2}";
        }

        if (! method_exists($user, 'hasPermission')) {
            abort(500, 'User::hasPermission method is missing');
        }

        if (! $user->hasPermission($slug)) {
            abort(403, __("Դուք չունեք ':permission' թույլտվություն", ['permission' => $slug]));
        }

        return $next($request);
    }
}
