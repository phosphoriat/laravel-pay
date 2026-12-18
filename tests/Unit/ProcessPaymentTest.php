<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\ProcessPayment;
use App\Payments\BankClient;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProcessPaymentTest extends TestCase
{
    private const string ID = '235dc89c-dd7b-4aa9-aca5-05ba6f5fddfb';

    public function test_queued_job_keeps_the_payment_id_and_leaves_retries_to_the_scheduler(): void
    {
        $job = unserialize(serialize(new ProcessPayment(self::ID)), ['allowed_classes' => [ProcessPayment::class]]);

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertSame(self::ID, $job->paymentId);
        $this->assertSame(1, $job->tries);
    }

    public static function ineligiblePayments(): iterable
    {
        yield 'missing payment' => [null];
        yield 'settled payment' => ['paid'];
        yield 'failed payment' => ['failed'];
        yield 'unknown status' => ['unknown'];
        yield 'early submission' => ['pending'];
        yield 'early status check' => ['checking'];
    }

    #[DataProvider('ineligiblePayments')]
    public function test_ineligible_job_leaves_payment_unchanged_and_never_calls_the_bank(?string $status): void
    {
        app()->instance('config', new Repository);
        config(['exporter.url' => 'https://bank.test', 'exporter.token' => 'fake']);
        Http::swap((new Factory)
            ->preventStrayRequests()
            ->fake());

        $payment = $status === null ? null : (object) [
            'id' => self::ID,
            'status' => $status,
            'next_attempt_at' => in_array($status, ['pending', 'checking'], true)
                ? CarbonImmutable::now()->addHour()
                : null,
        ];

        $query = $this->createMock(Builder::class);
        $query->expects($this->once())
            ->method('where')
            ->with('id', self::ID)
            ->willReturnSelf();
        $query->expects($this->once())
            ->method('lockForUpdate')
            ->willReturnSelf();
        $query->expects($this->once())
            ->method('first')
            ->willReturn($payment);
        $query->expects($this->never())
            ->method('update');

        $database = $this->createMock(ConnectionInterface::class);
        $database->method('transaction')
            ->willReturnCallback(fn (Closure $callback) => $callback());
        $database->expects($this->once())
            ->method('table')
            ->with('payments')
            ->willReturn($query);
        DB::swap($database);

        (new ProcessPayment(self::ID))->handle(new BankClient);

        Http::assertNothingSent();
    }
}
