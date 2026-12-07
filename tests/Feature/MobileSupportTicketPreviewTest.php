<?php

namespace Tests\Feature;

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Procurement\DocumentNumberGenerator;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MobileSupportTicketPreviewTest extends TestCase
{
    private const API_ENDPOINT = '/api/v1/support-tickets/preview-ticket-number';
    private const WEB_ENDPOINT = '/support-ticket/preview-ticket-number';

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 0, 0));

        config([
            'database.default' => 'support_ticket_preview_test',
            'database.connections.support_ticket_preview_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('support_ticket_preview_test');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->nullable();
            $table->foreignId('company_id')->constrained('companies');
            $table->string('status')->default('active');
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('ticket_number', 64)->nullable()->unique();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert(['id' => 10]);
        DB::table('companies')->insert([
            ['id' => 1, 'name' => 'Alpha Corp', 'code' => 'ALPHA', 'status' => 'active'],
            ['id' => 2, 'name' => 'Beta Corp', 'code' => 'BETA', 'status' => 'active'],
        ]);
        DB::table('branches')->insert([
            ['id' => 11, 'name' => 'Bengaluru HQ', 'code' => 'BLR', 'company_id' => 1, 'status' => 'active'],
            ['id' => 12, 'name' => 'Chennai Branch', 'code' => null, 'company_id' => 2, 'status' => 'active'],
        ]);
        DB::table('support_tickets')->insert([
            'id' => 1,
            'ticket_number' => 'ALPHA/BLR/ST/2627/10/0004',
            'company_id' => 1,
            'branch_id' => 11,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_preview_ticket_number_requires_authentication(): void
    {
        $this->getJson(self::API_ENDPOINT)->assertUnauthorized();
    }

    public function test_preview_ticket_number_returns_default_codes_when_no_params_are_provided(): void
    {
        $expected = app(DocumentNumberGenerator::class)->previewSupportTicketNumber('MSULLP', 'BRN', now());
        $this->assertSame('MSULLP/BRN/ST/2627/12/0001', $expected);
        $this->assertSame(['MSULLP', 'BRN'], SupportTicket::resolveTicketNumberCodes());

        $user = $this->makeUser();
        $this->actingAs($user, 'sanctum');

        $this->getJson(self::API_ENDPOINT)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ticket_number', $expected);

        $this->getJson(self::API_ENDPOINT.'?company_id=&branch_id=')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ticket_number', $expected);

        $this->actingAs($user, 'web')
            ->getJson(self::WEB_ENDPOINT)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('ticket_number', $expected);
    }

    public function test_preview_ticket_number_resolves_company_and_branch_matching_web_and_generator(): void
    {
        $generator = app(DocumentNumberGenerator::class);
        $user = $this->makeUser();

        $cases = [
            [
                'query' => 'company_id=1',
                'expected' => $generator->previewSupportTicketNumber('ALPHA', 'BRN', now()),
                'literal' => 'ALPHA/BRN/ST/2627/12/0001',
            ],
            [
                'query' => 'company_id=1&branch_id=11',
                'expected' => $generator->previewSupportTicketNumber('ALPHA', 'BLR', now()),
                'literal' => 'ALPHA/BLR/ST/2627/12/0005',
            ],
            [
                'query' => 'branch_id=11',
                'expected' => $generator->previewSupportTicketNumber('ALPHA', 'BLR', now()),
                'literal' => 'ALPHA/BLR/ST/2627/12/0005',
            ],
            [
                'query' => 'company_id=2&branch_id=12',
                'expected' => $generator->previewSupportTicketNumber('BETA', 'Chennai Branch', now()),
                'literal' => 'BETA/CHE/ST/2627/12/0001',
            ],
        ];

        $this->assertSame(['ALPHA', 'BLR'], SupportTicket::resolveTicketNumberCodes(1, 11));

        foreach ($cases as $case) {
            $this->assertSame($case['literal'], $case['expected']);

            $apiNumber = $this->actingAs($user, 'sanctum')
                ->getJson(self::API_ENDPOINT.'?'.$case['query'])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->json('data.ticket_number');

            $webNumber = $this->actingAs($user, 'web')
                ->getJson(self::WEB_ENDPOINT.'?'.$case['query'])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->json('ticket_number');

            $this->assertSame($case['expected'], $apiNumber);
            $this->assertSame($webNumber, $apiNumber);
        }
    }

    public function test_preview_ticket_number_validates_company_and_branch_ids(): void
    {
        $this->actingAs($this->makeUser(), 'sanctum');

        $this->getJson(self::API_ENDPOINT.'?company_id=9999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company_id');

        $this->getJson(self::API_ENDPOINT.'?branch_id=9999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('branch_id');

        $this->getJson(self::API_ENDPOINT.'?company_id=abc&branch_id=xyz')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['company_id', 'branch_id']);
    }

    private function makeUser(): User
    {
        $user = new User();
        $user->forceFill(['id' => 10]);

        return $user;
    }
}
