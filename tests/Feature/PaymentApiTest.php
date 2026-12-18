<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessPayment;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PaymentApiTest extends TestCase
{
    use DatabaseMigrations;

    private const QUOTE = 'a3040c6a-0c68-4f34-9b9b-0cd7a361601c';

    private User $importer;

    private int $dealId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['exporter.url' => 'https://bank.test', 'exporter.token' => 'fake']);
        Http::preventStrayRequests();

        $this->importer = User::factory()->create();
        DB::table('importer_accounts')
            ->insert([
                'user_id' => $this->importer->id,
                'available_kopecks' => 100_000,
            ]);
        $this->dealId = DB::table('deals')
            ->insertGetId([
                'importer_id' => $this->importer->id,
                'beneficiary_ref' => 'supplier-42',
                'amount_fen' => 5_000,
                'total_kopecks' => 70_001,
                'quote_id' => self::QUOTE,
                'quote_expires_at' => now()->addMinutes(20),
            ]);
    }

    private function pay(string $quote = self::QUOTE): TestResponse
    {
        return $this->actingAs($this->importer)
            ->postJson("/deals/{$this->dealId}/pay", ['quote_id' => $quote]);
    }

    private function assertNoReservation(): void
    {
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'unpaid']);
        $this->assertDatabaseHas('importer_accounts', [
            'user_id' => $this->importer->id,
            'available_kopecks' => 100_000,
            'reserved_kopecks' => 0,
        ]);
    }

    public function test_guest_receives_a_json_authentication_error(): void
    {
        $this->postJson("/deals/{$this->dealId}/pay", ['quote_id' => self::QUOTE])
            ->assertUnauthorized()
            ->assertJsonStructure(['message']);

        $this->assertNoReservation();
    }

    public static function wildcardAcceptErrors(): array
    {
        return [
            'guest' => [false, true, self::QUOTE, 401],
            'invalid quote' => [true, true, 'invalid', 422],
            'stale quote' => [true, true, 'd458d2b6-d664-4d34-a91c-9c833539ec93', 409],
            'missing CSRF token' => [true, false, self::QUOTE, 419],
        ];
    }

    #[DataProvider('wildcardAcceptErrors')]
    public function test_payment_errors_are_json_when_the_client_accepts_any_content_type(
        bool $authenticated,
        bool $withToken,
        string $quote,
        int $status,
    ): void {
        $this->app->instance('env', 'local');
        try {
            if ($authenticated) {
                $this->actingAs($this->importer);
            }
            if ($withToken) {
                $token = Str::random(40);
                $this->withSession(['_token' => $token])
                    ->withHeader('X-CSRF-TOKEN', $token);
            }

            $response = $this->postJson("/deals/{$this->dealId}/pay", ['quote_id' => $quote], ['Accept' => '*/*']);
            $response->assertStatus($status)
                ->assertHeaderMissing('Location')
                ->assertHeader('Content-Type', 'application/json')
                ->assertJsonStructure(['message']);
            if ($status === 422) {
                $response->assertJsonValidationErrors('quote_id');
            }
            $this->assertNoReservation();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public function test_session_payment_requires_a_valid_csrf_token(): void
    {
        // Laravel bypasses CSRF verification in the testing environment.
        $this->app->instance('env', 'local');
        try {
            $this->pay()->assertStatus(419);
            $this->assertNoReservation();
            $token = Str::random(40);
            $this->withSession(['_token' => $token])
                ->withHeader('X-CSRF-TOKEN', $token);
            $this->pay()->assertAccepted();
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    public static function invalidQuotes(): array
    {
        return [
            'missing' => [[]],
            'malformed' => [['quote_id' => 'invalid']],
            'array' => [['quote_id' => [self::QUOTE]]],
        ];
    }

    #[DataProvider('invalidQuotes')]
    public function test_quote_must_be_a_uuid(array $payload): void
    {
        $this->actingAs($this->importer)
            ->postJson("/deals/{$this->dealId}/pay", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quote_id');

        $this->assertNoReservation();
    }

    public static function invalidDealIds(): array
    {
        return [
            'missing deal' => ['0'],
            'negative' => ['-1'],
            'fractional' => ['1.5'],
            'above signed bigint' => ['9223372036854775808'],
        ];
    }

    #[DataProvider('invalidDealIds')]
    public function test_invalid_deal_id_returns_not_found(string $id): void
    {
        $this->actingAs($this->importer)
            ->postJson("/deals/{$id}/pay", ['quote_id' => self::QUOTE])
            ->assertNotFound();

        $this->assertNoReservation();
    }

    public function test_quote_uuid_case_does_not_change_payment_identity(): void
    {
        $uppercase = strtoupper(self::QUOTE);
        $id = $this->pay($uppercase)
            ->assertAccepted()
            ->json('payment_id');
        $this->assertTrue(Str::isUuid($id));
        $this->pay()
            ->assertAccepted()
            ->assertExactJson(['payment_id' => $id, 'status' => 'pending']);
        $this->assertDatabaseHas('payments', ['id' => $id, 'quote_id' => self::QUOTE]);

        Http::fake(fn (Request $request) => Http::response($request->data() + ['status' => 'settled']));
        app()->call([new ProcessPayment($id), 'handle']);

        $this->travel(21)->minutes();
        $this->pay($uppercase)
            ->assertOk()
            ->assertExactJson(['payment_id' => $id, 'status' => 'paid']);
        $this->assertDatabaseCount('payments', 1);
        Http::assertSentCount(1);
    }

    public function test_existing_payment_rejects_a_different_quote_without_changing_the_reserve(): void
    {
        $id = $this->pay()
            ->assertAccepted()
            ->json('payment_id');
        $this->pay((string) Str::uuid())->assertConflict();

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('payments', ['id' => $id, 'quote_id' => self::QUOTE, 'status' => 'pending']);
        $this->assertDatabaseHas('importer_accounts', [
            'user_id' => $this->importer->id,
            'available_kopecks' => 29_999,
            'reserved_kopecks' => 70_001,
        ]);
    }

    public function test_another_user_cannot_read_an_existing_payment_with_the_correct_quote(): void
    {
        $this->pay()->assertAccepted();

        $this->actingAs(User::factory()->create())
            ->postJson("/deals/{$this->dealId}/pay", ['quote_id' => self::QUOTE])
            ->assertNotFound()
            ->assertJsonMissingPath('payment_id');
    }

    public function test_client_cannot_override_the_confirmed_amounts_or_beneficiary(): void
    {
        $id = $this->actingAs($this->importer)
            ->postJson("/deals/{$this->dealId}/pay", [
                'quote_id' => self::QUOTE,
                'total_kopecks' => 1,
                'amount_fen' => 999_999,
                'beneficiary_ref' => 'different-supplier',
            ])
            ->assertAccepted()
            ->json('payment_id');

        $this->assertDatabaseHas('payments', [
            'id' => $id,
            'total_kopecks' => 70_001,
            'amount_fen' => 5_000,
            'beneficiary_ref' => 'supplier-42',
        ]);
        $this->assertDatabaseHas('importer_accounts', [
            'user_id' => $this->importer->id,
            'available_kopecks' => 29_999,
            'reserved_kopecks' => 70_001,
        ]);
    }

    public function test_payment_can_reserve_the_exact_available_balance(): void
    {
        $cost = 4_294_967_297;
        DB::table('importer_accounts')
            ->where('user_id', $this->importer->id)
            ->update(['available_kopecks' => $cost]);
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['total_kopecks' => $cost]);

        $id = $this->pay()
            ->assertAccepted()
            ->json('payment_id');
        $this->assertDatabaseHas('payments', ['id' => $id, 'total_kopecks' => $cost]);
        $this->assertDatabaseHas('importer_accounts', [
            'user_id' => $this->importer->id,
            'available_kopecks' => 0,
            'reserved_kopecks' => $cost,
        ]);
    }

    public function test_expiry_while_waiting_for_the_account_lock_rolls_back_the_reservation(): void
    {
        // Simulate the account update completing after the quote deadline.
        DB::listen(function (QueryExecuted $query) {
            $table = $query->connection
                ->getQueryGrammar()
                ->wrapTable('importer_accounts');
            if (str_starts_with($query->sql, "update {$table} set ")) {
                $this->travel(21)->minutes();
            }
        });

        $this->pay()->assertConflict();
        $this->assertNoReservation();
    }

    public function test_blank_beneficiary_cannot_be_replaced_by_client_input(): void
    {
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['beneficiary_ref' => '   ']);

        $this->actingAs($this->importer)
            ->postJson("/deals/{$this->dealId}/pay", [
                'quote_id' => self::QUOTE,
                'beneficiary_ref' => 'different-supplier',
            ])
            ->assertUnprocessable();

        $this->assertNoReservation();
    }
}
