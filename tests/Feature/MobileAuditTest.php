<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileAuditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
    }

    public function test_mobile_api_uses_the_dedicated_audit_permission(): void
    {
        $user = new User();
        $user->setRelation('roles', new Collection());
        $permission = new Permission();
        $permission->forceFill(['id' => 1, 'name' => 'audit:view']);
        $user->setRelation('permissions', new Collection([$permission]));
        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/v1/user-permissions')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/audit/history/1')->assertForbidden();
        $this->postJson('/api/v1/assets/1/audit')->assertForbidden();

        $permission->name = 'mobile.audit:view';
        $this->getJson('/api/v1/user-permissions')
            ->assertOk()
            ->assertJsonPath('data', ['mobile.audit:view', 'audit:view']);
    }

    public function test_submission_appends_to_existing_asset_history(): void
    {
        config([
            'database.default' => 'mobile_audit_test',
            'database.connections.mobile_audit_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        foreach (['companies', 'branches', 'branch_locations', 'users'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
                $table->string('name');
            });
        }
        Schema::table('companies', function (Blueprint $table) {
            $table->string('status')->default('active');
            $table->softDeletes();
        });
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_code');
            $table->string('asset_name');
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('status')->nullable();
            $table->string('operational_status')->nullable();
            $table->string('ownership_type')->nullable();
            $table->decimal('purchase_cost')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->id();
            $table->string('category_name');
            $table->unsignedBigInteger('parent_id')->nullable();
        });
        foreach (['asset_assignments', 'asset_documents', 'asset_maintenance', 'asset_warranties'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) use ($tableName) {
                $table->id();
                $table->unsignedBigInteger('asset_id');
                $table->timestamps();
                if ($tableName === 'asset_maintenance') {
                    $table->string('status');
                }
                if ($tableName === 'asset_warranties') {
                    $table->date('warranty_expire_date');
                }
            });
        }
        (require database_path('migrations/2026_01_05_100722_create_permission_tables.php'))->up();
        (require database_path('migrations/2026_07_18_160001_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_10_13_120000_add_audit_fields_to_assets_table.php'))->up();
        Schema::create('asset_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained();
            $table->foreignId('auditor_id')->nullable()->constrained('users');
            $table->string('audit_status', 50);
            $table->string('previous_status', 50)->nullable();
            $table->string('location_status', 50)->nullable();
            $table->text('remarks')->nullable();
            $table->timestamp('audited_at')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 10, 'name' => 'Test Auditor']);
        DB::table('assets')->insert([
            ['id' => 1, 'asset_code' => 'MSU-001', 'asset_name' => 'Current asset', 'audited_at' => now()->subDay(), 'audit_status' => 'not_found', 'audited_by' => 10],
            ['id' => 2, 'asset_code' => 'MSU-002', 'asset_name' => 'Legacy asset', 'audited_at' => '2026-11-04 12:46:00', 'audit_status' => ' Not Found ', 'audited_by' => 10],
            ['id' => 3, 'asset_code' => 'MSU-003', 'asset_name' => 'Pending asset', 'audited_at' => null, 'audit_status' => null, 'audited_by' => null],
        ]);
        DB::table('asset_audits')->insert([
            'asset_id' => 1,
            'audit_status' => 'Not Found',
            'location_status' => 'does_not_match',
            'remarks' => 'Previous observation',
            'audited_at' => now()->subDay(),
        ]);
        (require database_path('migrations/2026_11_26_000000_create_asset_audits_table.php'))->up();
        $metadata = require database_path('migrations/2026_11_26_000100_add_missing_metadata_to_asset_audits_table.php');
        $metadata->up();
        $metadata->up();
        $backfill = require database_path('migrations/2026_11_26_000200_backfill_legacy_asset_audits.php');
        $backfill->up();
        $backfill->up();
        $this->assertDatabaseCount('asset_audits', 2);
        $this->assertDatabaseHas('asset_audits', [
            'asset_id' => 2,
            'auditor_id' => 10,
            'audit_status' => 'Not Found',
            'audited_at' => '2026-11-04 12:46:00',
            'source' => 'legacy',
        ]);

        $user = User::findOrFail(10);
        $user->assignRole(Role::create(['name' => 'Super Admin']));
        $user->givePermissionTo(Permission::create(['name' => 'dashboard.asset:view']));
        $this->actingAs($user, 'sanctum');

        $this->postJson('/api/v1/audit/submit', [
            'asset_id' => 1,
            'audit_status' => 'Audited',
            'remarks' => 'Latest observation',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ])->assertOk()->assertJsonPath('data.new_audit_status', 'Audited');

        $this->assertDatabaseHas('asset_audits', [
            'asset_id' => 1,
            'audit_status' => 'Audited',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $this->assertSame('Audited', Asset::findOrFail(1)->latestAudit->audit_status);

        $this->postJson('/api/v1/assets/1/audit', [
            'audit_status' => 'Audited',
            'latitude' => 91,
        ])->assertUnprocessable()->assertJsonValidationErrors('latitude');

        $this->getJson('/api/v1/audit/history/MSU-001')
            ->assertOk()
            ->assertJsonPath('data.total_audits', 2)
            ->assertJsonPath('data.history.0.audit_status', 'Audited')
            ->assertJsonPath('data.history.1.audit_status', 'Not Found');

        $this->withoutVite()->actingAs($user, 'web');
        $this->get('/asset/1?tab=audits')
            ->assertOk()
            ->assertSee('id="audits-section"', false)
            ->assertSee('Remarks / Observation')
            ->assertSeeInOrder(['Location Matches', 'Latest observation', 'Location Does Not Match', 'Previous observation']);
        $this->get('/asset/2?tab=audits')->assertOk()->assertSee('04 Nov 2026, 12:46 PM');
        $this->get('/asset/3?tab=audits')->assertOk()->assertSee('No Audit History Found');
        $this->get('/dashboard/asset')
            ->assertOk()
            ->assertSee('id="assetAuditChart"', false)
            ->assertSeeInOrder(['Audit History', 'Recent Assignments', 'Recent Maintenance', 'Expiring Warranties'])
            ->assertViewHas('assetAuditChartSeries', fn ($series) => array_column($series, 'value') === [1, 1, 1]);
    }
}
