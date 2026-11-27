<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SupportTicketCompletionFileService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MobileTicketCompletionTest extends TestCase
{
    private const ENDPOINT = '/api/v1/support-tickets/complete/11';

    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');

        config([
            'database.default' => 'ticket_completion_test',
            'database.connections.ticket_completion_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        foreach (['users', 'vendors'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->id();
            });
        }

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->unsignedBigInteger('asset_id');
            $table->foreignId('vendor_id')->nullable()->constrained();
            $table->decimal('total_cost', 10, 2)->nullable();
            $table->string('status');
            $table->string('completed_file')->nullable();
            $table->json('completed_files')->nullable();
            $table->text('completed_ticket_commands')->nullable();
            $table->timestamp('marked_completed_at')->nullable();
            $table->timestamps();
        });

        foreach ([
            '2026_01_27_164715_create_support_ticket_assignments_table.php',
            '2026_01_29_023703_create_support_ticket_status_logs_table.php',
            '2026_02_02_035922_add_is_active_to_support_ticket_assignments_table.php',
            '2026_02_06_025141_create_support_ticket_activities_table.php',
            '2026_03_04_094511_create_device_tokens_table.php',
        ] as $migration) {
            (require database_path("migrations/{$migration}"))->up();
        }

        DB::table('users')->insert([['id' => 10], ['id' => 20]]);
        DB::table('support_tickets')->insert([
            'id' => 11,
            'created_by' => 10,
            'asset_id' => 50,
            'status' => 'accepted',
        ]);
        DB::table('support_ticket_assignments')->insert([
            'support_ticket_id' => 11,
            'user_id' => 20,
            'assigned_by' => 10,
            'is_active' => true,
        ]);

        $user = new User();
        $user->forceFill(['id' => 20]);
        $this->actingAs($user, 'sanctum');
    }

    public function test_asset_linked_ticket_can_be_completed_without_vendor_or_cost(): void
    {
        Queue::fake();
        $attachment = UploadedFile::fake()->create('completion.jpg', 1, 'image/jpeg');
        $this->partialMock(SupportTicketCompletionFileService::class)
            ->shouldReceive('store')
            ->once()
            ->with([$attachment])
            ->andReturn(['completion.jpg']);

        $this->post(self::ENDPOINT, [
            'completed_ticket_commands' => 'Completed the repair.',
            'completed_file' => $attachment,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('support_tickets', [
            'id' => 11,
            'status' => 'completed',
            'updated_by' => 20,
            'vendor_id' => null,
            'total_cost' => null,
            'completed_file' => 'completion.jpg',
            'completed_ticket_commands' => 'Completed the repair.',
        ]);
    }

    public function test_completion_still_requires_notes_and_an_attachment_and_checks_provided_values(): void
    {
        $response = $this->postJson(self::ENDPOINT, [
            'vendor_id' => 999,
            'total_cost' => -1,
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors([
            'completed_ticket_commands',
            'completed_file',
            'vendor_id',
            'total_cost',
        ]);
        $this->assertDatabaseHas('support_tickets', ['id' => 11, 'status' => 'accepted']);
    }
}
