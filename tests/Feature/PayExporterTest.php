<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ExporterPaid;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\PaymentTestCase;

final class PayExporterTest extends PaymentTestCase
{
    private function onNextCommit(callable $callback): void
    {
        DB::connection()
            ->getEventDispatcher()
            ->listen(TransactionCommitted::class, function () use (&$callback) {
                $once = $callback;
                $callback = null;
                if ($once) {
                    $once();
                }
            });
    }

    public function test_duplicate_click_and_job_do_not_pay_twice(): void
    {
        $id = $this->start();
        $this->assertSame($id, $this->start());
        $this->assertDatabaseCount('payments', 1);
        $this->assertFunds(29_999, 70_001);

        Http::fake(fn (Request $request) => Http::response($request->data() + ['status' => 'settled']));
        $this->process($id);
        $this->process($id);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://bank.test/transfers'
            && $r->hasHeader('Idempotency-Key', $id)
            && $r['reference'] === $id && $r['quote_id'] === $this->quoteId
            && $r['amount_fen'] === 5_000 && $r['total_kopecks'] === 70_001
            && $r['beneficiary_ref'] === 'beneficiary-42');
        $this->pay()
            ->assertOk()
            ->assertJson(['payment_id' => $id, 'status' => 'paid']);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'paid']);
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_insufficient_funds_do_not_create_payment(): void
    {
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['total_kopecks' => 100_001]);
        $this->pay()->assertUnprocessable();
        $this->assertDatabaseCount('payments', 0);
        $this->assertFunds(100_000, 0);
    }

    public function test_missing_bank_configuration_prevents_new_reservations(): void
    {
        config(['exporter.url' => 'https://']);
        $this->pay()->assertStatus(503);
        config(['exporter.url' => 'https://bank.test', 'exporter.token' => '']);
        $this->pay()->assertStatus(503);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'unpaid']);
        $this->assertFunds(100_000, 0);
    }

    public function test_bank_url_with_a_query_or_fragment_cannot_reserve_funds(): void
    {
        Http::fake();
        foreach (['?env=sandbox', '#sandbox'] as $suffix) {
            config(['exporter.url' => 'https://bank.test/api'.$suffix]);
            $this->pay()->assertStatus(503);
        }

        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'unpaid']);
        $this->assertFunds(100_000, 0);
        Http::assertNothingSent();
    }

    public function test_missing_configuration_does_not_block_status_or_local_refunds(): void
    {
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['quote_expires_at' => now()->addSeconds(30)]);
        $id = $this->start();
        config(['exporter.token' => null]);
        Http::fake();

        $this->process($id);
        $this->assertSame($id, $this->start());
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'pending', 'first_attempt_at' => null]);
        $this->assertFunds(29_999, 70_001);

        $this->travel(31)->seconds();
        $this->process($id);
        Http::assertNothingSent();
        $this->assertFunds(100_000, 0);
        $this->pay()
            ->assertOk()
            ->assertJson(['payment_id' => $id, 'status' => 'failed']);
    }

    public function test_configuration_loss_after_submission_preserves_the_reserve_until_reconciliation(): void
    {
        $id = $this->start();
        $this->fakeTransferWithLostResponse($id);
        $this->process($id);
        config(['exporter.url' => null]);
        $this->travel(21)->minutes();
        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        $this->assertFunds(29_999, 70_001);
        Http::assertSentCount(1);

        config(['exporter.url' => 'https://bank.test']);
        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertFunds(29_999, 0);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        Http::assertSentCount(2);
    }

    public function test_another_deal_cannot_spend_reserved_money(): void
    {
        $this->start();
        $otherQuote = (string) Str::uuid();
        $otherDeal = $this->createDeal($otherQuote);
        $this->postJson("/deals/{$otherDeal}/pay", ['quote_id' => $otherQuote])
            ->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
        $this->assertFunds(29_999, 70_001);
    }

    public function test_wrong_owner_changed_or_expired_quote_cannot_reserve_money(): void
    {
        $this->actingAs(User::factory()->create());
        $this->pay()->assertNotFound();
        $this->actingAs($this->importer);
        $this->pay((string) Str::uuid())->assertConflict();
        $this->travel(21)->minutes();
        $this->pay()->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        $this->assertFunds(100_000, 0);
    }

    public function test_lost_response_requires_status_check_before_settlement(): void
    {
        $id = $this->start();
        $methods = [];
        $sent = [];
        Http::fake(function (Request $request) use (&$methods, &$sent, $id) {
            $methods[] = $request->method();
            if ($request->method() === 'POST') {
                $sent = $request->data();
                throw new ConnectionException('Ответ потерян после исполнения перевода');
            }
            $this->assertSame("https://bank.test/transfers/{$id}", $request->url());

            return Http::response($sent + ['status' => 'settled']);
        });

        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        $this->assertFunds(29_999, 70_001);
        Event::assertNotDispatched(ExporterPaid::class);

        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(['POST', 'GET'], $methods);
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_final_rejection_releases_reserve_once(): void
    {
        $id = $this->start();
        Http::fake(fn (Request $request) => Http::response($request->data() + ['status' => 'rejected']));
        $this->process($id);
        $this->process($id);

        $this->assertFunds(100_000, 0);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'failed']);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'failed']);
        Http::assertSentCount(1);
        Event::assertNotDispatched(ExporterPaid::class);
    }

    public function test_verified_not_found_allows_resubmission_with_same_key_and_payload(): void
    {
        $id = $this->start();
        config(['exporter.allow_replay' => true]);
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request;

            return match (count($requests)) {
                1 => Http::response([], 503),
                2 => Http::response($requests[0]->data() + ['status' => 'not_found']),
                3 => Http::response($request->data() + ['status' => 'settled']),
            };
        });

        $this->process($id);
        $this->assertFunds(29_999, 70_001);
        $this->travel(65)->seconds();
        $this->process($id);

        $this->assertSame(['POST', 'GET', 'POST'], array_map(fn ($r) => $r->method(), $requests));
        $this->assertTrue($requests[0]->hasHeader('Idempotency-Key', $id));
        $this->assertTrue($requests[2]->hasHeader('Idempotency-Key', $id));
        $this->assertSame($requests[0]->data(), $requests[2]->data());
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_mismatched_bank_response_cannot_confirm_payment(): void
    {
        $id = $this->start();
        Http::fake(fn (Request $request) => Http::response([
            'status' => 'settled', 'total_kopecks' => 70_002,
        ] + $request->data()));

        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        $this->assertFunds(29_999, 70_001);
        Event::assertNotDispatched(ExporterPaid::class);
    }

    public function test_conflicting_bank_statuses_keep_funds_reserved_until_a_verified_lookup(): void
    {
        $id = $this->start();
        $transfer = [];
        Http::fake(function (Request $request) use (&$transfer) {
            if ($request->method() === 'POST') {
                $transfer = $request->data();
                $body = json_encode($transfer + ['status' => 'settled'], JSON_THROW_ON_ERROR);

                return Http::response(substr($body, 0, -1).',"status":"rejected"}', 200, ['Content-Type' => 'application/json']);
            }

            return Http::response($transfer + ['status' => 'settled']);
        });

        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        $this->assertFunds(29_999, 70_001);
        Event::assertNotDispatched(ExporterPaid::class);

        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_mismatched_not_found_does_not_authorize_another_post(): void
    {
        config(['exporter.allow_replay' => true]);
        $id = $this->start();
        Http::fake(fn (Request $request) => $request->method() === 'POST'
            ? Http::response([], 503)
            : Http::response(['reference' => $id, 'status' => 'not_found', 'amount_fen' => 5_001]));

        $this->process($id);
        $this->travel(65)->seconds();
        $this->process($id);

        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        $this->assertFunds(29_999, 70_001);
        Event::assertNotDispatched(ExporterPaid::class);
    }

    public function test_not_found_after_ten_minutes_requires_reconciliation_even_with_a_valid_quote(): void
    {
        config(['exporter.allow_replay' => true]);
        $id = $this->start();
        Log::spy();
        Http::fake(fn (Request $request) => $request->method() === 'POST'
            ? Http::response([], 503)
            : Http::response(['reference' => $id, 'status' => 'not_found']));

        $this->process($id);
        $this->travel(10)->minutes();
        $this->process($id);

        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertFunds(29_999, 70_001);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Требуется сверка перевода с банком.', ['payment_id' => $id]);
    }

    public function test_replay_is_blocked_if_quote_expires_during_the_bank_lookup(): void
    {
        config(['exporter.allow_replay' => true]);
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['quote_expires_at' => now()->addSeconds(70)]);
        $id = $this->start();
        Http::fake(function (Request $request) use ($id) {
            if ($request->method() === 'POST') {
                return Http::response([], 503);
            }
            $this->travel(6)->seconds();

            return Http::response(['reference' => $id, 'status' => 'not_found']);
        });

        $this->process($id);
        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertFunds(29_999, 70_001);
        $this->pay()
            ->assertAccepted()
            ->assertJsonPath('status', 'checking');
    }

    public function test_changed_deal_blocks_finalization_until_the_original_terms_are_restored(): void
    {
        $id = $this->start();
        $this->fakeTransferWithLostResponse($id);
        $this->process($id);
        $deal = DB::table('deals')
            ->where('id', $this->dealId);
        $deal->update(['beneficiary_ref' => 'different-beneficiary']);
        $this->travel(65)->seconds();
        try {
            $this->process($id);
            $this->fail('Settlement must check the terms of the locked deal.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Сделка изменилась', $error->getMessage());
        }

        $this->assertFunds(29_999, 70_001);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);
        Event::assertNotDispatched(ExporterPaid::class);
        $deal->update(['beneficiary_ref' => 'beneficiary-42']);
        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(
            ['POST', 'GET', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_quote_expires_before_first_attempt_and_nothing_is_sent(): void
    {
        $id = $this->start();
        $this->travel(21)->minutes();
        Http::fake();
        $this->process($id);

        Http::assertNothingSent();
        $this->assertFunds(100_000, 0);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'failed']);
    }

    public function test_interrupted_refund_of_an_expired_quote_can_be_retried_locally(): void
    {
        $id = $this->start();
        $this->travel(21)->minutes();
        Http::fake();
        $interrupt = true;
        DB::listen(function (QueryExecuted $query) use (&$interrupt) {
            $table = $query->connection
                ->getQueryGrammar()
                ->wrapTable('importer_accounts');
            if ($interrupt && str_starts_with($query->sql, "update {$table} set ")) {
                $interrupt = false;
                throw new \RuntimeException('Interrupted refund');
            }
        });

        try {
            $this->process($id);
            $this->fail('The local refund should have rolled back.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Interrupted refund', $error->getMessage());
        }

        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'pending', 'first_attempt_at' => null]);
        $this->assertFunds(29_999, 70_001);
        $this->process($id);
        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'failed', 'first_attempt_at' => null]);
        $this->assertDatabaseHas('deals', ['id' => $this->dealId, 'status' => 'failed']);
        $this->assertFunds(100_000, 0);
        Http::assertNothingSent();
    }

    public function test_expiry_during_claim_leaves_a_retryable_local_refund(): void
    {
        $id = $this->start();
        Http::fake();
        $this->onNextCommit(fn () => $this->travel(21)->minutes());

        $this->process($id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'pending', 'first_attempt_at' => null]);
        $this->process($id);
        $this->assertFunds(100_000, 0);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'failed']);
        Http::assertNothingSent();
    }

    public function test_stale_worker_cannot_refund_a_transfer_submitted_by_another_worker(): void
    {
        config(['exporter.allow_replay' => true]);
        DB::table('deals')
            ->where('id', $this->dealId)
            ->update(['quote_expires_at' => now()->addSeconds(70)]);
        $id = $this->start();
        $this->fakeTransferWithLostResponse($id);

        // Pause the first worker immediately after it commits its claim. The second
        // worker submits while the quote is valid, then the first resumes after expiry.
        $this->onNextCommit(function () use ($id) {
            $this->travel(65)->seconds();
            $this->process($id);
            $this->travel(8)->seconds();
        });
        $this->process($id);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['reference'] === $id);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking', 'attempt_no' => 2]);
        $this->assertFunds(29_999, 70_001);

        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(
            ['GET', 'POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_not_found_and_expiry_after_submission_do_not_release_the_reserve(): void
    {
        $id = $this->start();
        Http::fake(fn (Request $r) => Http::response([
            'reference' => $id,
            'status' => $r->method() === 'POST' ? 'processing' : 'not_found',
        ]));

        $this->process($id);
        $this->process($id); // Duplicate job before the next status check is due.
        Http::assertSentCount(1);
        $this->travel(65)->seconds();
        $this->process($id); // Resubmission is disabled by default.
        config(['exporter.allow_replay' => true]);
        $this->travel(21)->minutes();
        $this->process($id);
        Http::assertSentCount(3);
        $this->assertSame(
            ['POST', 'GET', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertFunds(29_999, 70_001);
        $this->pay()
            ->assertAccepted()
            ->assertJsonPath('status', 'checking');
        Event::assertNotDispatched(ExporterPaid::class);
    }

    public function test_failure_after_bank_settlement_is_reconciled_without_a_second_post(): void
    {
        $id = $this->start();
        $sent = [];
        Http::fake(function (Request $r) use (&$sent) {
            $this->assertSame(0, DB::transactionLevel());
            if ($r->method() === 'POST') {
                $sent = $r->data();
                // Simulate a reserve mismatch after submission and before recording the result.
                DB::table('importer_accounts')
                    ->where('user_id', $this->importer->id)
                    ->update(['reserved_kopecks' => 0]);
            }

            return Http::response($sent + ['status' => 'settled']);
        });

        try {
            $this->process($id);
            $this->fail('Должна была сработать проверка резерва.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Резерв расходится', $error->getMessage());
        }
        Event::assertNotDispatched(ExporterPaid::class);
        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'checking']);

        DB::table('importer_accounts')
            ->where('user_id', $this->importer->id)
            ->update(['reserved_kopecks' => 70_001]);
        $this->travel(65)->seconds();
        $this->process($id);
        $this->assertSame(
            ['POST', 'GET'],
            Http::recorded()
                ->map(fn ($pair) => $pair[0]->method())
                ->all()
        );
        $this->assertFunds(29_999, 0);
        Event::assertDispatchedTimes(ExporterPaid::class, 1);
    }

    public function test_mail_exception_after_commit_does_not_reverse_payment(): void
    {
        $id = $this->start();
        Event::fakeExcept([ExporterPaid::class]);
        Event::listen(ExporterPaid::class, function () {
            $this->assertSame(0, DB::transactionLevel());
            throw new \RuntimeException('Ошибка почтового сервера');
        });
        Http::fake(fn (Request $r) => Http::response($r->data() + ['status' => 'settled']));

        try {
            $this->process($id);
            $this->fail('Исключение слушателя не возникло.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Ошибка почтового сервера', $error->getMessage());
        }

        $this->assertDatabaseHas('payments', ['id' => $id, 'status' => 'paid']);
        $this->assertFunds(29_999, 0);
        $this->process($id);
        Http::assertSentCount(1);
    }

    public function test_parallel_clicks_return_one_payment_id(): void
    {
        $request = [$this->dealId, $this->quoteId];
        [$a, $b] = $this->concurrentPayments([$request, $request]);

        $this->assertSame(202, $a[0]);
        $this->assertSame($a, $b);
        $this->assertDatabaseCount('payments', 1);
        $this->assertFunds(29_999, 70_001);
    }

    public function test_parallel_deals_cannot_overdraw_one_account(): void
    {
        $other = (string) Str::uuid();
        $responses = $this->concurrentPayments([
            [$this->dealId, $this->quoteId], [$this->createDeal($other), $other],
        ]);

        $this->assertEqualsCanonicalizing([202, 422], array_column($responses, 0));
        $this->assertDatabaseCount('payments', 1);
        $this->assertFunds(29_999, 70_001);
    }

    private function concurrentPayments(array $requests): array
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Для проверки блокировок требуется PostgreSQL.');
        }

        $tag = 'test-'.Str::uuid();
        $workers = [];
        try {
            // Release the account lock only once both processes are waiting on locks.
            DB::transaction(function () use ($requests, $tag, &$workers) {
                DB::table('importer_accounts')
                    ->where('user_id', $this->importer->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                foreach ($requests as [$deal, $quote]) {
                    $worker = new Process([PHP_BINARY, base_path('tests/Support/pay-in-process.php')],
                        base_path(), ['APP_ENV' => 'testing']);
                    $worker->setInput(json_encode([
                        DB::connection()->getConfig(), $tag, $this->importer->id, $deal, $quote,
                    ], JSON_THROW_ON_ERROR));
                    $worker->start();
                    $workers[] = $worker;
                }
                $end = microtime(true) + 10;
                do {
                    foreach ($workers as $worker) {
                        $this->assertProcessIsRunning($worker);
                    }
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    $waiting = DB::selectOne(
                        "SELECT count(*) AS n FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'",
                        [$tag],
                    )->n;
                    if ((int) $waiting === 2) {
                        return;
                    }
                    usleep(20_000);
                } while (microtime(true) < $end);
                $this->fail('Два запроса не дошли одновременно до блокировки PostgreSQL.');
            });

            return array_map(function (Process $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

                return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $workers);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    private function assertProcessIsRunning(Process $worker): void
    {
        if (! $worker->isRunning()) {
            $this->fail('Процесс завершился раньше времени. '.$worker->getErrorOutput().$worker->getOutput());
        }
    }
}
