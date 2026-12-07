<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileAssetMaintenanceFilterTest extends TestCase
{
    public function test_mobile_maintenance_filter_matches_the_dashboard_bucket(): void
    {
        URL::forceRootUrl('http://localhost');
        config([
            'database.default' => 'maintenance_filter_test',
            'database.connections.maintenance_filter_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);

        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->string('asset_name');
            $table->string('asset_code')->nullable();
            $table->string('serial_no')->nullable();
            $table->string('status');
            $table->string('operational_status')->default('working');
            $table->timestamps();
        });
        Schema::create('asset_maintenance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained();
            $table->string('status');
        });
        Schema::create('asset_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('asset_id')->constrained();
        });

        DB::table('assets')->insert([
            ['id' => 1, 'asset_name' => 'Lifecycle maintenance', 'status' => 'under_maintenance', 'operational_status' => 'working'],
            ['id' => 2, 'asset_name' => 'Operational maintenance', 'status' => 'available', 'operational_status' => 'under_maintenance'],
            ['id' => 3, 'asset_name' => 'Printer with open maintenance', 'status' => 'assigned', 'operational_status' => 'working'],
            ['id' => 4, 'asset_name' => 'Disposed asset', 'status' => 'disposed', 'operational_status' => 'under_maintenance'],
            ['id' => 5, 'asset_name' => 'Completed maintenance', 'status' => 'available', 'operational_status' => 'working'],
        ]);
        DB::table('asset_maintenance')->insert([
            ['asset_id' => 3, 'status' => 'pending'],
            ['asset_id' => 3, 'status' => 'in_progress'],
            ['asset_id' => 4, 'status' => 'pending'],
            ['asset_id' => 5, 'status' => 'completed'],
        ]);

        $user = new User();
        $user->forceFill(['id' => 10]);
        $user->setRelation('roles', new Collection([new Role(['name' => 'Admin'])]));
        $this->actingAs($user, 'sanctum');

        $endpoint = '/api/v1/assets?status=under_maintenance';
        $response = $this->getJson($endpoint.'&status_scope=dashboard')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 3);
        $this->assertEqualsCanonicalizing([1, 2, 3], array_column($response->json('data'), 'id'));

        $this->getJson($endpoint.'&status_scope=dashboard&search=Printer')
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.id', 3);

        $this->getJson($endpoint)
            ->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.id', 1);
    }
}
