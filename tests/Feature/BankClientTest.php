<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\BankResult;
use App\Payments\BankClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\TestCase;

final class BankClientTest extends TestCase
{
    private const string ID = '235dc89c-dd7b-4aa9-aca5-05ba6f5fddfb';

    private const array TERMS = [
        'quote_id' => '2725bbcc-1320-443a-b5da-5277bff3a607',
        'amount_fen' => 5_000,
        'total_kopecks' => 70_001,
        'beneficiary_ref' => 'beneficiary-42',
    ];

    private BankClient $bank;

    private stdClass $payment;

    protected function setUp(): void
    {
        parent::setUp();

        config(['exporter.url' => 'https://bank.test', 'exporter.token' => 'fake']);
        Http::preventStrayRequests();
        $this->bank = new BankClient;
        $this->payment = (object) ['id' => self::ID, ...self::TERMS];
    }

    #[DataProvider('unconfirmedResponses')]
    public function test_untrusted_responses_cannot_finalize_or_authorize_a_retry(array|string $body, int $code): void
    {
        Http::fake(fn () => Http::response($body, $code));

        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->submit($this->payment));
        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->status($this->payment));
    }

    public static function unconfirmedResponses(): iterable
    {
        $transfer = ['reference' => self::ID, ...self::TERMS];
        $settled = ['status' => 'settled', ...$transfer];
        $rejected = ['status' => 'rejected', ...$transfer];
        $missing = ['reference' => self::ID, 'status' => 'not_found'];

        yield 'HTTP 404 with not_found' => [$missing, 404];
        yield 'server error with a rejection' => [$rejected, 503];
        yield 'redirect with a settlement' => [$settled, 307];
        yield 'malformed JSON' => ['{"status":"settled",', 200];
        yield 'conflicting statuses' => ['{"status":"settled",'.substr(json_encode($rejected, JSON_THROW_ON_ERROR), 1), 200];
        yield 'escaped duplicate reference' => ['{"\u0072eference":"other",'.substr(json_encode($missing, JSON_THROW_ON_ERROR), 1), 200];
        yield 'missing status' => [$transfer, 200];
        yield 'unknown status' => [['status' => 'accepted', ...$transfer], 200];
        yield 'not_found for another payment' => [['reference' => 'other'] + $missing, 200];
        yield 'not_found with no reference' => [['status' => 'not_found', ...self::TERMS], 200];
        yield 'not_found with another quote' => [$missing + ['quote_id' => self::ID], 200];
        yield 'not_found with another transfer amount' => [$missing + ['amount_fen' => 5_001], 200];
        yield 'not_found with a string cost' => [$missing + ['total_kopecks' => '70001'], 200];
        yield 'not_found with a null beneficiary' => [$missing + ['beneficiary_ref' => null], 200];
        yield 'wrong payment' => [['reference' => 'other'] + $settled, 200];
        yield 'wrong quote' => [['quote_id' => self::ID] + $rejected, 200];
        yield 'wrong transfer amount' => [['amount_fen' => 5_001] + $settled, 200];
        yield 'cost as a string' => [['total_kopecks' => '70001'] + $rejected, 200];
        yield 'wrong beneficiary' => [['beneficiary_ref' => 'other'] + $settled, 200];
        yield 'incomplete rejection' => [['reference' => self::ID, 'status' => 'rejected'], 200];
    }

    public function test_only_a_status_lookup_can_report_not_found(): void
    {
        Http::fake(fn () => Http::response(['reference' => self::ID, 'status' => 'not_found']));

        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->submit($this->payment));
        $this->assertSame(BankResult::NOT_FOUND, $this->bank->status($this->payment));
    }

    public function test_not_found_accepts_a_matching_subset_of_the_transfer_terms(): void
    {
        Http::fake(fn () => Http::response([
            'reference' => self::ID,
            'status' => 'not_found',
            'quote_id' => self::TERMS['quote_id'],
            'amount_fen' => self::TERMS['amount_fen'],
        ]));

        $this->assertSame(BankResult::NOT_FOUND, $this->bank->status($this->payment));
    }

    public function test_status_lookup_accepts_a_verified_final_rejection(): void
    {
        Http::fake(fn () => Http::response(['reference' => self::ID, 'status' => 'rejected', ...self::TERMS]));

        $this->assertSame(BankResult::REJECTED, $this->bank->status($this->payment));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://bank.test/transfers/'.self::ID
            && $request->hasHeader('Authorization', 'Bearer fake')
            && ! $request->hasHeader('Idempotency-Key'));
    }

    public function test_connection_failure_during_a_status_lookup_is_unconfirmed(): void
    {
        Http::fake(['*' => Http::failedConnection()]);

        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->status($this->payment));
    }
}
