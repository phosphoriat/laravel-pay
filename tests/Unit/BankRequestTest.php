<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\BankResult;
use App\Payments\BankClient;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use stdClass;

// Isolate the config container and HTTP facade without booting Laravel.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BankRequestTest extends TestCase
{
    private const string URL = 'https://bank.test/api/v1/';

    private const string TOKEN = 'test-token';

    private const array TRANSFER = [
        'reference' => '235dc89c-dd7b-4aa9-aca5-05ba6f5fddfb',
        'quote_id' => '2725bbcc-1320-443a-b5da-5277bff3a607',
        'amount_fen' => 4_294_967_297,
        'total_kopecks' => 9_007_199_254_740_993,
        'beneficiary_ref' => 'supplier-42',
    ];

    private BankClient $bank;

    private stdClass $payment;

    protected function setUp(): void
    {
        parent::setUp();

        app()->instance('config', new Repository);
        config(['exporter.url' => self::URL, 'exporter.token' => self::TOKEN]);
        Http::swap((new Factory)->preventStrayRequests());

        $this->bank = new BankClient;
        $this->payment = (object) [
            'id' => self::TRANSFER['reference'],
            'quote_id' => self::TRANSFER['quote_id'],
            'amount_fen' => (string) self::TRANSFER['amount_fen'],
            'total_kopecks' => (string) self::TRANSFER['total_kopecks'],
            'beneficiary_ref' => self::TRANSFER['beneficiary_ref'],
            'importer_id' => 42,
            'attempt_no' => 1,
        ];
    }

    public static function invalidConfiguration(): iterable
    {
        yield 'missing URL' => [null, self::TOKEN];
        yield 'insecure URL' => ['http://bank.test', self::TOKEN];
        yield 'missing host' => ['https:///transfers', self::TOKEN];
        yield 'URL with whitespace' => ['https://bank.test/invalid path', self::TOKEN];
        yield 'URL with query' => [self::URL.'?env=sandbox', self::TOKEN];
        yield 'URL with empty query' => [self::URL.'?', self::TOKEN];
        yield 'URL with fragment' => [self::URL.'#sandbox', self::TOKEN];
        yield 'URL with empty fragment' => [self::URL.'#', self::TOKEN];
        yield 'non-string URL' => [['https://bank.test'], self::TOKEN];
        yield 'missing token' => [self::URL, null];
        yield 'empty token' => [self::URL, ''];
        yield 'whitespace token' => [self::URL, " \t\n"];
        yield 'non-string token' => [self::URL, true];
    }

    #[DataProvider('invalidConfiguration')]
    public function test_invalid_configuration_prevents_bank_requests(mixed $url, mixed $token): void
    {
        config(['exporter.url' => $url, 'exporter.token' => $token]);
        Http::fake();

        $this->assertFalse(BankClient::isConfigured());
        foreach (['submit', 'status'] as $method) {
            try {
                $this->bank->{$method}($this->payment);
                $this->fail("Expected {$method} to reject invalid configuration.");
            } catch (LogicException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_submit_sends_only_bank_fields_and_preserves_large_integer_amounts(): void
    {
        Http::fake(fn () => Http::response(self::TRANSFER + ['status' => 'settled'], 201));

        $this->assertSame(BankResult::SETTLED, $this->bank->submit($this->payment));

        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::URL.'transfers', $request->url());
        $this->assertSame(['Bearer '.self::TOKEN], $request->header('Authorization'));
        $this->assertSame([self::TRANSFER['reference']], $request->header('Idempotency-Key'));
        $this->assertSame(['application/json'], $request->header('Accept'));
        $this->assertTrue($request->isJson());
        $this->assertCount(count(self::TRANSFER), $request->data());
        foreach (self::TRANSFER as $key => $value) {
            $this->assertSame($value, $request[$key]);
        }
    }

    public function test_lookup_sends_no_transfer_body_or_submission_key(): void
    {
        Http::fake(fn () => Http::response(self::TRANSFER + ['status' => 'settled']));

        $this->assertSame(BankResult::SETTLED, $this->bank->status($this->payment));

        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        $this->assertSame('GET', $request->method());
        $this->assertSame(self::URL.'transfers/'.self::TRANSFER['reference'], $request->url());
        $this->assertSame(['Bearer '.self::TOKEN], $request->header('Authorization'));
        $this->assertFalse($request->hasHeader('Idempotency-Key'));
        $this->assertSame('', $request->body());
    }

    public function test_rate_limiting_does_not_trigger_an_immediate_second_submission(): void
    {
        Http::fake(fn () => Http::response(self::TRANSFER + ['status' => 'rejected'], 429, ['Retry-After' => '1']));

        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->submit($this->payment));
        Http::assertSentCount(1);
    }

    public function test_redirect_does_not_forward_payment_or_credentials_to_another_host(): void
    {
        Http::fake([
            self::URL.'transfers' => Http::response('', 307, ['Location' => 'https://other.test/transfers']),
            '*' => Http::response(self::TRANSFER + ['status' => 'settled']),
        ]);

        $this->assertSame(BankResult::UNCONFIRMED, $this->bank->submit($this->payment));
        Http::assertSentCount(1);
    }
}
