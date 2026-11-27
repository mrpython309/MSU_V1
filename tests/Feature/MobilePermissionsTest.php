<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobilePermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        config([
            'database.default' => 'mobile_permissions_test',
            'database.connections.mobile_permissions_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
    }

    public function test_user_mobile_permissions_can_be_updated_and_reset_independently(): void
    {
        $this->runMigrations(
            '0001_01_01_000000_create_users_table.php',
            '2026_01_05_100722_create_permission_tables.php',
        );
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->assignRole(Role::create(['name' => 'Super Admin']));
        $user = User::create(['name' => 'Employee', 'email' => 'employee@example.test']);
        $employeeRole = Role::create(['name' => 'Auditor']);
        $user->assignRole($employeeRole);
        $webPermission = Permission::create(['name' => 'roles:view']);
        $user->givePermissionTo($webPermission);

        $this->actingAs($admin);
        $this->postJson('/mobile-permissions/user', [
            'user_id' => $user->id,
            'permissions' => ['users:edit'],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');

        $this->post('/mobile-permissions/user', [
            'user_id' => $user->id,
            'permissions' => ['mobile.audit:view'],
        ])->assertRedirect(route('mobile-permissions.index'));
        $this->assertEqualsCanonicalizing(
            ['roles:view', 'mobile.audit:view'],
            $user->fresh()->getDirectPermissions()->pluck('name')->all(),
        );

        $employeeRole->givePermissionTo($webPermission, 'mobile.dashboard:view', 'mobile.support-ticket:create', 'mobile.audit:view');
        $this->post('/mobile-permissions/role', [
            'role_id' => $employeeRole->id,
            'permissions' => ['mobile.asset:view'],
        ])->assertRedirect(route('mobile-permissions.index'));
        $this->assertEqualsCanonicalizing(
            ['roles:view', 'mobile.asset:view', 'mobile.dashboard:view', 'mobile.support-ticket:create'],
            $employeeRole->fresh()->permissions->pluck('name')->all(),
        );
        $this->assertTrue($user->fresh()->hasDirectPermission('mobile.audit:view'));

        $this->post('/mobile-permissions/user-reset', [
            'user_id' => $user->id,
        ])->assertRedirect(route('mobile-permissions.index'));
        $this->assertSame(['roles:view'], $user->fresh()->getDirectPermissions()->pluck('name')->all());

        $this->actingAs($user);
        $this->postJson('/mobile-permissions/user-reset', ['user_id' => $admin->id])->assertForbidden();
    }

    public function test_settings_menu_opens_the_mobile_permissions_matrix(): void
    {
        $this->withoutVite();
        $this->runMigrations(
            '0001_01_01_000000_create_users_table.php',
            '2026_01_02_175549_create_companies_table.php',
            '2026_01_05_100722_create_permission_tables.php',
            '2026_07_18_160001_create_notifications_table.php',
        );
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_status')->default('active');
        });

        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $admin->assignRole(Role::create(['name' => 'Super Admin']));
        $role = Role::create(['name' => 'Auditor']);

        $this->actingAs($admin)->get('/mobile-permissions')
            ->assertOk()
            ->assertSee('Mobile Permissions')
            ->assertSee('Role-Based Mobile Module Permissions')
            ->assertSee('value="mobile.asset:view"', false)
            ->assertSee('value="mobile.audit:view"', false)
            ->assertSee('value="mobile.support-ticket:view"', false)
            ->assertDontSee('mobile.dashboard:view')
            ->assertDontSee('mobile.support-ticket:create')
            ->assertSee('form="form-role-'.$role->id.'"', false)
            ->assertSee('id="form-role-'.$role->id.'"', false);

        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@example.test']);
        $viewer->assignRole(Role::create(['name' => 'Admin']));
        $viewer->givePermissionTo(Permission::create(['name' => 'roles:view']));
        $this->actingAs($viewer)->get('/mobile-permissions')
            ->assertOk()
            ->assertSee('View only')
            ->assertDontSee('id="form-role-'.$role->id.'"', false);
    }

    private function runMigrations(string ...$migrations): void
    {
        foreach ($migrations as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
    }
}
