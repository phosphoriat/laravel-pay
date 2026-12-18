<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Events\ExporterPaid;
use App\Jobs\ProcessPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class PaymentTestCase extends TestCase
{
    // Testing ExporterPaid requires real database commits.
    use DatabaseMigrations;

    protected User $importer;

    protected int $dealId;

    protected string $quoteId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['exporter.url' => 'https://bank.test', 'exporter.token' => 'fake', 'exporter.allow_replay' => false]);
        Http::preventStrayRequests();
        Event::fake([ExporterPaid::class]);

        $this->importer = User::factory()->create();
        $this->actingAs($this->importer);
        DB::table('importer_accounts')
            ->insert([
                'user_id' => $this->importer->id,
                'available_kopecks' => 100_000,
            ]);
        $this->quoteId = (string) Str::uuid();
        $this->dealId = $this->createDeal($this->quoteId);
    }

    protected function createDeal(string $quoteId): int
    {
        return DB::table('deals')
            ->insertGetId([
                'importer_id' => $this->importer->id,
                'beneficiary_ref' => 'beneficiary-42',
                'amount_fen' => 5_000,
                'total_kopecks' => 70_001,
                'quote_id' => $quoteId,
                'quote_expires_at' => now()->addMinutes(20),
            ]);
    }

    protected function pay(?string $quoteId = null): TestResponse
    {
        return $this->postJson("/deals/{$this->dealId}/pay", [
            'quote_id' => $quoteId ?? $this->quoteId,
        ]);
    }

    protected function start(): string
    {
        return $this->pay()
            ->assertAccepted()
            ->assertJsonPath('status', 'pending')
            ->json('payment_id');
    }

    protected function process(string $id): void
    {
        app()->call([new ProcessPayment($id), 'handle']);
    }

    protected function fakeTransferWithLostResponse(string $id): void
    {
        $sent = [];
        Http::fake(function (Request $request) use ($id, &$sent) {
            $this->assertSame(0, DB::transactionLevel());
            if ($request->method() === 'POST') {
                $sent = $request->data();

                return Http::response([], 503);
            }

            return Http::response($sent
                ? $sent + ['status' => 'settled']
                : ['reference' => $id, 'status' => 'not_found']);
        });
    }

    protected function assertFunds(int $available, int $reserved): void
    {
        $this->assertDatabaseHas('importer_accounts', [
            'user_id' => $this->importer->id,
            'available_kopecks' => $available,
            'reserved_kopecks' => $reserved,
        ]);
    }
}
