<?php

namespace App\Http\Middleware;

use App\Http\Controllers\MobilePermissionController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileAuditPermission
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (!$user->hasAnyRole(MobilePermissionController::FULL_ACCESS_ROLES)
            && !$user->getAllPermissions()->contains('name', 'mobile.audit:view')) {
            return response()->json(['message' => 'Unauthorized action.'], 403);
        }

        return $next($request);
    }
}
