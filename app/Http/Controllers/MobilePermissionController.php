<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class MobilePermissionController extends Controller
{
    public const FULL_ACCESS_ROLES = ['superadmin', 'Super Admin', 'Admin', 'admin'];

    private const ROLE_MATRIX_PERMISSION_KEYS = [
        'mobile.asset:view',
        'mobile.audit:view',
        'mobile.support-ticket:view',
    ];

    /**
     * Dedicated mobile application module permissions.
     * Completely isolated from web application permissions so managing mobile access
     * has ZERO side-effects on the web application.
     */
    public const MOBILE_PERMISSIONS = [
        'mobile.dashboard:view' => [
            'key' => 'mobile.dashboard:view',
            'client_key' => 'dashboard:view',
            'name' => 'Dashboard',
            'description' => 'Access mobile home metrics, status overviews and dashboards',
            'icon' => 'bx bx-home-circle',
            'color' => 'primary',
        ],
        'mobile.asset:view' => [
            'key' => 'mobile.asset:view',
            'client_key' => 'asset:view',
            'name' => 'Assets Module',
            'description' => 'Browse and view organization assets, specifications and status',
            'icon' => 'bx bx-box',
            'color' => 'success',
        ],
        'mobile.audit:view' => [
            'key' => 'mobile.audit:view',
            'client_key' => 'audit:view',
            'name' => 'Asset Audit',
            'description' => 'Conduct physical QR scans, asset audits and view audit logs',
            'icon' => 'bx bx-qr-scan',
            'color' => 'warning',
        ],
        'mobile.support-ticket:view' => [
            'key' => 'mobile.support-ticket:view',
            'client_key' => 'support-ticket:view',
            'name' => 'Support Tickets',
            'description' => 'Access helpdesk ticketing system, active tickets and status tracking',
            'icon' => 'bx bx-support',
            'color' => 'info',
        ],
        'mobile.support-ticket:create' => [
            'key' => 'mobile.support-ticket:create',
            'client_key' => 'support-ticket:create',
            'name' => 'Create Tickets',
            'description' => 'Allow user to submit new incident/request tickets from mobile',
            'icon' => 'bx bx-plus-circle',
            'color' => 'danger',
        ],
    ];

    public function index(Request $request)
    {
        $this->ensureMobilePermissionsExist();

        $roles = Role::with('permissions')->orderBy('name')->get();

        $usersQuery = User::with(['roles', 'permissions'])->where('employee_status', 'active');
        if ($request->filled('search')) {
            $search = trim($request->search);
            $usersQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }
        $users = $usersQuery->orderBy('name')->paginate(15)->withQueryString();

        $mobilePermissions = array_intersect_key(self::MOBILE_PERMISSIONS, array_flip(self::ROLE_MATRIX_PERMISSION_KEYS));
        $canEditRoles = $request->user()->can('roles:edit')
            || $request->user()->hasAnyRole(['superadmin', 'Super Admin']);

        return view('master.mobile_permissions.index', compact('roles', 'users', 'mobilePermissions', 'canEditRoles'));
    }

    public function updateRolePermissions(Request $request)
    {
        $validated = $request->validate([
            'role_id' => 'required|integer|exists:roles,id',
            'permissions' => 'nullable|array',
            'permissions.*' => ['required', 'string', Rule::in(self::ROLE_MATRIX_PERMISSION_KEYS)],
        ]);

        $this->ensureMobilePermissionsExist();
        $role = DB::transaction(function () use ($validated) {
            $role = Role::query()->lockForUpdate()->findOrFail($validated['role_id']);
            $retainedPermissions = $role->permissions->whereNotIn('name', self::ROLE_MATRIX_PERMISSION_KEYS);
            $role->syncPermissions($retainedPermissions, $validated['permissions'] ?? []);

            return $role;
        }, 3);

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return redirect()->route('mobile-permissions.index')->with('success', "Mobile module permissions for role '{$role->name}' updated successfully without affecting web permissions.");
    }

    public function updateUserPermissions(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'permissions' => 'nullable|array',
            'permissions.*' => ['required', 'string', Rule::in(array_keys(self::MOBILE_PERMISSIONS))],
        ]);

        $this->ensureMobilePermissionsExist();
        $user = $this->replaceDirectMobilePermissions($validated['user_id'], $validated['permissions'] ?? []);

        return redirect()->route('mobile-permissions.index')->with('success', "Mobile module permissions for user '{$user->email}' updated successfully.");
    }

    public function resetUserPermissions(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $user = $this->replaceDirectMobilePermissions($validated['user_id'], []);

        return redirect()->route('mobile-permissions.index')->with('success', "Direct mobile permissions for user '{$user->email}' cleared. User now follows role defaults.");
    }

    private function replaceDirectMobilePermissions(int $userId, array $selectedKeys): User
    {
        return DB::transaction(function () use ($userId, $selectedKeys) {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $mobilePermissions = $user->permissions->whereIn('name', array_keys(self::MOBILE_PERMISSIONS));

            $user->permissions()->detach($mobilePermissions->modelKeys());
            $user->unsetRelation('permissions');
            $user->givePermissionTo($selectedKeys);

            return $user;
        }, 3);
    }

    private function ensureMobilePermissionsExist(): void
    {
        foreach (self::MOBILE_PERMISSIONS as $key => $info) {
            foreach (['web', 'api'] as $guard) {
                Permission::firstOrCreate([
                    'name' => $key,
                    'guard_name' => $guard,
                ]);
            }
        }
    }
}
