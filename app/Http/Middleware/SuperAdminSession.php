<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Every /super page needs a signed-in platform super-admin, except the
 * sign-in pages themselves. Each controller method used to call check() on
 * its own, and some forgot (the CMS stats update/delete/toggle could be
 * called anonymously); this guards the whole group, including future routes.
 */
class SuperAdminSession
{
    private const OPEN = [
        'saas.super.login', 'saas.super.authenticate', 'saas.super.logout',
        'saas.super.master.form', 'saas.super.master.auth',
    ];

    public function handle(Request $request, Closure $next)
    {
        if (in_array($request->route()?->getName(), self::OPEN, true)
            || $request->session()->get('saas_super_admin')) {
            return $next($request);
        }

        return $request->expectsJson()
            ? response()->json(['message' => 'Unauthenticated.'], 401)
            : redirect('/super/login');
    }
}
