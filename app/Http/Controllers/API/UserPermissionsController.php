<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Controllers\MobilePermissionController;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

class UserPermissionsController extends Controller
{
    use ApiResponse;
    public function userPermissions(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return $this->error('You are not logged in', 401);
        }

        $modules = MobilePermissionController::MOBILE_PERMISSIONS;
        $clientKeys = array_column($modules, 'client_key');

        if ($user->hasAnyRole(MobilePermissionController::FULL_ACCESS_ROLES)) {
            return $this->success(Permission::pluck('name')->merge($clientKeys)->unique()->values()->all());
        }

        $assignedKeys = $user->getAllPermissions()->pluck('name')->unique();
        $clientPermissions = $assignedKeys->diff($clientKeys);

        foreach ($modules as $mobileKey => $module) {
            if ($assignedKeys->containsStrict($mobileKey)) {
                $clientPermissions->push($module['client_key']);
            }
        }

        return $this->success($clientPermissions->unique()->values()->all());
    }
}
