<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MobileTicketRejectionTest extends TestCase
{
    private const ENDPOINT = '/api/v1/support-tickets/reject/8';

    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');

        config([
            'database.default' => 'ticket_rejection_test',
            'database.connections.ticket_rejection_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->string('status');
            $table->timestamps();
        });
        foreach ([
            '2026_01_05_100722_create_permission_tables.php',
            '2026_01_27_164715_create_support_ticket_assignments_table.php',
            '2026_01_28_093421_create_support_ticket_commands_table.php',
            '2026_01_29_023703_create_support_ticket_status_logs_table.php',
            '2026_02_02_035922_add_is_active_to_support_ticket_assignments_table.php',
            '2026_02_06_025141_create_support_ticket_activities_table.php',
            '2026_03_04_094511_create_device_tokens_table.php',
        ] as $migration) {
            (require database_path("migrations/{$migration}"))->up();
        }

        DB::table('users')->insert([['id' => 10], ['id' => 20]]);
        DB::table('support_tickets')->insert([
            'id' => 8,
            'created_by' => 10,
            'status' => 'completed',
        ]);
    }

    public function test_creator_can_reject_a_completed_ticket_once(): void
    {
        Queue::fake();
        DB::table('device_tokens')->insert(['user_id' => 10, 'device_token' => 'creator-device']);
        $this->signIn(10);

        $payload = ['reject_reason' => 'The issue is still present.'];
        $this->postJson(self::ENDPOINT, $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->postJson(self::ENDPOINT, $payload)->assertForbidden();

        $this->assertDatabaseHas('support_tickets', [
            'id' => 8, 'status' => 'rejected', 'updated_by' => 10,
        ]);
        $this->assertDatabaseHas('support_ticket_commands', [
            'support_ticket_id' => 8,
            'user_id' => 10,
            'ticket_response' => 'Rejected: The issue is still present.',
        ]);
        $this->assertDatabaseCount('support_ticket_commands', 1);
        $this->assertDatabaseHas('support_ticket_status_logs', [
            'support_ticket_id' => 8,
            'old_status' => 'completed',
            'new_status' => 'rejected',
            'changed_by' => 10,
        ]);
        $this->assertDatabaseCount('support_ticket_status_logs', 1);
        $this->assertDatabaseHas('support_ticket_activities', [
            'support_ticket_id' => 8, 'user_id' => 10, 'event' => 'status_changed',
        ]);
        Queue::assertPushed(SendPushNotification::class, fn ($job) =>
            $job->tokens->all() === ['creator-device']
            && $job->data === ['type' => 'support_ticket', 'ref_id' => '8']
        );
        Queue::assertPushed(SendPushNotification::class, 1);
    }

    public function test_rejection_requires_authentication_permission_and_a_valid_reason(): void
    {
        Queue::fake();
        $payload = ['reject_reason' => 'The issue is still present.'];

        $this->postJson(self::ENDPOINT, $payload)->assertUnauthorized();
        $this->signIn(20);
        $this->postJson(self::ENDPOINT, $payload)->assertForbidden();

        $this->signIn(10);
        $this->postJson(self::ENDPOINT, ['reject_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reject_reason');
        $this->postJson(self::ENDPOINT, ['reject_reason' => str_repeat('x', 5001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reject_reason');
        $this->postJson('/api/v1/support-tickets/reject/999', $payload)->assertNotFound();

        $this->assertDatabaseHas('support_tickets', ['id' => 8, 'status' => 'completed']);
        $this->assertDatabaseCount('support_ticket_commands', 0);
        Queue::assertNothingPushed();
    }

    private function signIn(int $id): void
    {
        $user = new User();
        $user->forceFill(['id' => $id]);
        $user->setRelation('roles', new Collection());
        $this->actingAs($user, 'sanctum');
    }
}
