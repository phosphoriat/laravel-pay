<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ExporterPaid;
use App\Jobs\ProcessPayment;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use RedisException;
use RuntimeException;
use Tests\Support\PaymentTestCase;

final class PaymentQueueTest extends PaymentTestCase
{
    private function pollPayments(): void
    {
        $poll = collect(Schedule::events())->firstWhere('description', 'exporter-payments');
        $this->assertNotNull($poll);
        $poll->run(app());
    }

    private function nextDeal(): void
    {
        $this->quoteId = (string) Str::uuid();
        $this->dealId = $this->createDeal($this->quoteId);
    }

    private function startBatch(int $count, int $balance, ?int $expiresInSeconds = null): void
    {
        DB::table('importer_accounts')
            ->update(['available_kopecks' => $balance]);
        for ($i = 0; $i < $count; $i++) {
            if ($i > 0) {
                $this->nextDeal();
            }
            if ($expiresInSeconds !== null) {
                DB::table('deals')
                    ->where('id', $this->dealId)
                    ->update(['quote_expires_at' => now()->addSeconds($expiresInSeconds)]);
            }
            $this->start();
        }
    }

    private function requireRedis(): void
    {
        if (config('queue.default') !== 'redis') {
            $this->markTestSkipped('Requires a Redis test queue.');
        }
    }

    public function test_scheduler_discovers_due_work_even_if_an_earlier_job_was_lost(): void
    {
        Queue::fake();
        $id = $this->start();
        $this->pollPayments();
        Queue::assertPushedOn('payments', ProcessPayment::class, fn ($job) => $job->paymentId === $id);
        $this->travel(10)->seconds();
        $this->pollPayments();
        Queue::assertPushed(ProcessPayment::class, 1);

        $this->travel(51)->seconds();
        $this->pollPayments();
        Queue::assertPushed(ProcessPayment::class, 2);

        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));
        $this->process($id);
        $this->pollPayments();
        Queue::assertPushed(ProcessPayment::class, 2);
    }

    public function test_database_queue_skips_waiting_jobs_and_replaces_lost_jobs(): void
    {
        config(['queue.default' => 'database']);
        $this->startBatch(100, 10_000_000);
        $this->travel(5)->seconds();
        $this->nextDeal();
        $last = $this->start();

        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 100);
        $this->assertDatabaseHas('payments', ['id' => $last, 'queued_job_id' => null]);
        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->travel(10)->minutes();
        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 101);
        $this->assertSame(
            101,
            DB::table('payments')
                ->distinct()
                ->count('queued_job_id')
        );

        $lost = DB::table('payments')
            ->where('id', $last)
            ->value('queued_job_id');
        DB::table('jobs')
            ->where('id', $lost)
            ->delete();
        $this->assertDatabaseHas('payments', ['id' => $last, 'queued_job_id' => null]);
        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 101);
        $this->assertNotNull(
            DB::table('payments')
                ->where('id', $last)
                ->value('queued_job_id')
        );
    }

    public function test_database_queue_runs_the_next_status_check_only_when_due(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->start();
        $this->fakeTransferWithLostResponse($id);

        $this->pollPayments();
        Queue::pop('payments')->fire();
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking', 'queued_job_id' => null]);
        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 0);

        $this->travel(65)->seconds();
        $this->pollPayments();
        Queue::pop('payments')->fire();
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid', 'queued_job_id' => null]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFunds(29_999, 0);
        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
    }

    private function runBrokenRefund(): void
    {
        // Use the real worker so that Laravel invokes the failed-job callback.
        $job = Queue::pop('payments');
        $this->assertNotNull($job);
        try {
            app('queue.worker')->process('database', $job, new WorkerOptions);
            $this->fail('A refund with inconsistent deal terms must fail.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Сделка изменилась', $error->getMessage());
        }
    }

    public function test_a_full_batch_of_failed_refunds_cannot_starve_a_new_payment(): void
    {
        config(['queue.default' => 'database']);
        $this->startBatch(100, 10_000_000);

        DB::table('deals')
            ->where('status', 'pending')
            ->update(['beneficiary_ref' => 'different']);
        $this->travel(21)->minutes();
        $this->nextDeal();
        $last = $this->start();
        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));

        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 100);
        $this->assertDatabaseHas('payments', ['id' => $last, 'queued_job_id' => null]);
        for ($i = 0; $i < 100; $i++) {
            $this->runBrokenRefund();
        }
        $this->assertDatabaseCount('jobs', 0);
        Http::assertNothingSent();

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 1);
        Queue::pop('payments')->fire();
        $this->assertDatabaseHas('payments', ['id' => $last, 'status' => 'paid']);
        $this->assertFunds(10_000_000 - 101 * 70_001, 100 * 70_001);
        Http::assertSentCount(1);
    }

    public function test_a_corrected_refund_releases_the_reserve_once_after_backoff(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->start();
        Http::fake();
        $this->travel(21)->minutes();
        DB::table('deals')
            ->update(['beneficiary_ref' => 'different']);
        $this->pollPayments();
        $this->runBrokenRefund();
        DB::table('deals')
            ->update(['beneficiary_ref' => 'beneficiary-42']);

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertFunds(29_999, 70_001);

        $this->travel(51)->seconds();
        $this->pollPayments();
        Queue::pop('payments')->fire();
        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'failed', 'first_attempt_at' => null]);
        $this->assertFunds(100_000, 0);
        Http::assertNothingSent();
    }

    public function test_late_failure_callback_cannot_postpone_a_replacement_refund(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->start();
        $this->travel(21)->minutes();
        Http::fake();
        $original = null;
        Event::listen(JobQueueing::class, function (JobQueueing $event) use (&$original) {
            $original ??= $event->job;
        });

        $this->pollPayments();
        Queue::pop('payments')->delete();
        $this->pollPayments();
        $original->failed(new RuntimeException('Old worker failed'));
        $this->assertDatabaseHas('payments', ['id' => $id, 'refund_failures' => 0]);

        Queue::pop('payments')->fire();
        $this->assertFunds(100_000, 0);
        Http::assertNothingSent();
    }

    public function test_persistent_refund_failures_require_review_without_releasing_money(): void
    {
        config(['queue.default' => 'database']);
        $id = $this->start();
        Http::fake();
        $this->travel(21)->minutes();
        DB::table('deals')
            ->update(['beneficiary_ref' => 'different']);
        foreach ([60, 120] as $delay) {
            $this->pollPayments();
            $this->runBrokenRefund();
            $this->travel($delay - 5)->seconds();
            $this->pollPayments();
            $this->assertDatabaseCount('jobs', 0);
            $this->travel(6)->seconds();
        }
        $this->pollPayments();
        $this->runBrokenRefund();

        $this->travel(1)->day();
        $this->pollPayments();
        $this->process($id);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('payments', [
            'id' => $id, 'status' => 'manual_review', 'next_attempt_at' => null, 'first_attempt_at' => null,
        ]);
        $this->pay()
            ->assertAccepted()
            ->assertExactJson(['payment_id' => $id, 'status' => 'manual_review']);
        $this->assertFunds(29_999, 70_001);
        Http::assertNothingSent();
        Event::assertNotDispatched(ExporterPaid::class);
    }

    public function test_redis_push_failure_does_not_delay_other_jobs_or_lose_the_failed_payment(): void
    {
        $this->requireRedis();
        $this->startBatch(3, 300_000, expiresInSeconds: 30);
        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));

        $failedId = null;
        Event::listen(JobQueueing::class, function (JobQueueing $event) use (&$failedId) {
            if ($failedId === null) {
                $failedId = $event->job->paymentId;
                throw new RuntimeException('Temporary queue failure');
            }
        });
        try {
            $this->pollPayments();
            $this->fail('The failed dispatch must be reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('Temporary queue failure', $error->getMessage());
        }
        $this->assertSame(2, Queue::size('payments'));
        $this->assertDatabaseHas('payments', ['id' => $failedId, 'dispatch_until' => null]);

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertSame(3, Queue::size('payments'));
        while ($job = Queue::pop('payments')) {
            $job->fire();
        }
        $this->assertSame(
            3,
            DB::table('payments')
                ->where('status', 'paid')
                ->count()
        );
        $this->assertFunds(300_000 - 3 * 70_001, 0);
        Http::assertSentCount(3);
    }

    public function test_redis_outage_recovers_at_the_next_poll_before_quotes_expire(): void
    {
        $this->requireRedis();
        $this->startBatch(3, 300_000, expiresInSeconds: 30);
        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));

        // Use an unavailable connection for this poll only. Leave the Redis service running.
        config([
            'queue.default' => 'offline',
            'queue.connections.offline' => ['connection' => 'offline'] + config('queue.connections.redis'),
            'database.redis.offline' => ['host' => '127.0.0.1', 'port' => 1, 'max_retries' => 0],
        ]);
        try {
            $this->pollPayments();
            $this->fail('The unavailable Redis connection must be reported.');
        } catch (RedisException) {
            $this->assertSame(
                0,
                DB::table('payments')
                    ->whereNotNull('dispatch_until')
                    ->count()
            );
        } finally {
            config(['queue.default' => 'redis']);
        }

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertSame(3, Queue::size('payments'));
        while ($job = Queue::pop('payments')) {
            $job->fire();
        }
        $this->assertSame(
            3,
            DB::table('payments')
                ->where('status', 'paid')
                ->count()
        );
        $this->assertFunds(300_000 - 3 * 70_001, 0);
        Http::assertSentCount(3);
    }

    public function test_redis_acknowledgement_loss_cannot_submit_twice(): void
    {
        $this->requireRedis();
        $id = $this->start();
        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));
        $first = true;
        Event::listen(JobQueued::class, function () use (&$first) {
            if ($first) {
                $first = false;
                throw new RuntimeException('Lost acknowledgement');
            }
        });
        try {
            $this->pollPayments();
            $this->fail('The acknowledgement error must be reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('Lost acknowledgement', $error->getMessage());
        }

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertSame(2, Queue::size('payments'));
        Queue::pop('payments')->fire();
        Queue::pop('payments')->fire();
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        $this->assertFunds(29_999, 0);
        Http::assertSentCount(1);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_late_redis_push_error_does_not_clear_a_new_dispatch_lease(): void
    {
        $this->requireRedis();
        $id = $this->start();
        $first = true;
        Event::listen(JobQueueing::class, function () use (&$first) {
            if ($first) {
                $first = false;
                $this->travel(61)->seconds();
                $this->pollPayments();
                throw new RuntimeException('Old dispatch timed out');
            }
        });
        try {
            $this->pollPayments();
            $this->fail('The failed dispatch must be reported.');
        } catch (RuntimeException $error) {
            $this->assertSame('Old dispatch timed out', $error->getMessage());
        }

        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertSame(1, Queue::size('payments'));
        Queue::pop('payments')->delete();
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'pending']);
    }

    public function test_redis_redelivery_cannot_submit_a_second_transfer(): void
    {
        $this->requireRedis();
        $id = $this->start();
        $this->fakeTransferWithLostResponse($id);
        $this->assertSame(0, Queue::size('payments'));
        $this->pollPayments();
        $this->travel(10)->seconds();
        $this->pollPayments();
        $this->assertSame(1, Queue::size('payments'));

        // The worker is delayed beyond the dispatch lease. Both jobs reach Redis.
        $this->travel(55)->seconds();
        $this->pollPayments();
        $this->assertSame(2, Queue::size('payments'));
        Queue::pop('payments')->fire();
        Queue::pop('payments')->fire();
        $this->assertSame(0, Queue::size('payments'));
        Http::assertSentCount(1);
        $this->assertFunds(29_999, 70_001);

        $this->travel(65)->seconds();
        $this->pollPayments();
        Queue::pop('payments')->fire();
        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertSame(0, Queue::size('payments'));
        $this->assertFunds(29_999, 0);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_scheduler_skips_a_payment_locked_by_another_postgres_connection(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks.');
        }

        config(['queue.default' => 'database', 'database.connections.locker' => DB::connection()->getConfig()]);
        DB::table('importer_accounts')
            ->update(['available_kopecks' => 200_000]);
        $lockedId = $this->start();
        $this->nextDeal();
        $freeId = $this->start();

        $locker = DB::connection('locker');
        $locker->beginTransaction();
        try {
            $locker->table('payments')
                ->where('id', $lockedId)
                ->lockForUpdate()
                ->firstOrFail();
            DB::transaction(function () {
                DB::statement("SET LOCAL lock_timeout = '2s'");
                $this->pollPayments();
            });
            $this->assertDatabaseCount('jobs', 1);
            $this->assertDatabaseHas('payments', ['id' => $lockedId, 'queued_job_id' => null]);
            $this->assertNotNull(
                DB::table('payments')
                    ->where('id', $freeId)
                    ->value('queued_job_id')
            );
        } finally {
            $locker->rollBack();
            DB::purge('locker');
        }

        $this->pollPayments();
        $this->assertDatabaseCount('jobs', 2);
    }
}
