<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Events\ExporterPaid;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\TestCase;

final class ExporterPaidTest extends TestCase
{
    private const string PAYMENT_ID = '235dc89c-dd7b-4aa9-aca5-05ba6f5fddfb';

    private DatabaseTransactionsManager $transactions;

    private Dispatcher $events;

    private array $received = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->transactions = new DatabaseTransactionsManager;
        $this->events = new Dispatcher;
        $this->events->setTransactionManagerResolver(fn () => $this->transactions);
        $this->events->listen(ExporterPaid::class, function (ExporterPaid $event) {
            $this->received[] = [$event->paymentId, $event->dealId];
        });
    }

    public function test_listeners_receive_payment_once_after_the_outermost_commit(): void
    {
        $this->transactions->begin('payments', 1);
        $this->transactions->begin('payments', 2);
        $this->events->dispatch(new ExporterPaid(self::PAYMENT_ID, 42));
        $this->assertSame([], $this->received);

        $this->transactions->commit('payments', 2, 1);
        $this->assertSame([], $this->received);

        $this->transactions->commit('payments', 1, 0);
        $this->assertSame([[self::PAYMENT_ID, 42]], $this->received);
    }

    public function test_rolled_back_payment_is_not_announced_on_the_next_commit(): void
    {
        $this->transactions->begin('payments', 1);
        $this->events->dispatch(new ExporterPaid(self::PAYMENT_ID, 42));
        $this->transactions->rollback('payments', 0);

        $this->transactions->begin('payments', 1);
        $this->transactions->commit('payments', 1, 0);
        $this->assertSame([], $this->received);
    }
}
