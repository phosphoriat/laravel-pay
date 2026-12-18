<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\BankResult;
use App\Events\ExporterPaid;
use App\Payments\BankClient;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use stdClass;
use Throwable;

final class ProcessPayment implements ShouldQueue
{
    use Queueable;

    private const int MAX_REFUND_FAILURES = 3;

    public int $timeout = 30;

    public int $tries = 1; // The scheduler retries payments based on next_attempt_at.

    public function __construct(
        public readonly string $paymentId,
        private readonly ?string $dispatchToken = null,
    ) {}

    public function handle(BankClient $bank): void
    {
        $p = $this->claim();
        if (! $p) {
            return;
        }

        $now = now();
        $expires = CarbonImmutable::parse($p->quote_expires_at);
        if ($now->gte($p->next_attempt_at) || ($p->status === 'pending' && $now->gte($expires))) {
            if ($p->status === 'pending') {
                // We have not sent a POST. Restore pending only if no other worker
                // claimed the payment. The next poll can safely submit or refund it.
                DB::table('payments')
                    ->where('id', $p->id)
                    ->where('status', 'checking')
                    ->where('attempt_no', $p->attempt_no)
                    ->update(['status' => 'pending', 'first_attempt_at' => null, 'next_attempt_at' => $now]);
            }

            return;
        }

        if ($p->status === 'pending') {
            $result = $bank->submit($p);
        } else {
            // The bank may have completed the transfer. Check its status by UUID first.
            $result = $bank->status($p);
            $retryUntil = CarbonImmutable::parse($p->first_attempt_at)->addMinutes(10);
            if ($result === BankResult::NOT_FOUND
                && config('exporter.allow_replay') === true
                && now()->lt($p->next_attempt_at)
                && now()->lt($expires)
                && now()->lt($retryUntil)) {
                // Replay the same key and payload only if the bank guarantees deduplication.
                $result = $bank->submit($p);
            }
            if (now()->gte($retryUntil) && ! in_array($result, [BankResult::SETTLED, BankResult::REJECTED], true)) {
                Log::warning('Требуется сверка перевода с банком.', ['payment_id' => $p->id]);
            }
        }

        match ($result) {
            BankResult::SETTLED => $this->finish($p, true),
            BankResult::REJECTED => $this->finish($p, false),
            default => null, // Keep the funds reserved and check again later.
        };
    }

    public function failed(?Throwable $exception): void
    {
        if (! isset($this->dispatchToken)) {
            return;
        }

        DB::transaction(function () {
            // Laravel deletes the job before calling failed(). A new poll may
            // already own this payment even though the old refund rolled back.
            $now = CarbonImmutable::now();
            $payment = DB::table('payments')
                ->where('id', $this->paymentId)
                ->where('dispatch_token', $this->dispatchToken)
                ->where('status', 'pending')
                ->whereNull('first_attempt_at')
                ->where('quote_expires_at', '<=', $now)
                ->where('next_attempt_at', '<=', $now)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                return;
            }

            $failures = $payment->refund_failures + 1;
            $review = $failures >= self::MAX_REFUND_FAILURES;
            DB::table('payments')
                ->where('id', $this->paymentId)
                ->update([
                    'refund_failures' => $failures,
                    'status' => $review ? 'manual_review' : 'pending',
                    'next_attempt_at' => $review ? null : $now->addMinutes(2 ** ($failures - 1)),
                    'dispatch_until' => null,
                    'dispatch_token' => null,
                ]);

            if ($review) {
                Log::error('Требуется ручная сверка резерва по истёкшей котировке.', ['payment_id' => $this->paymentId]);
            }
        }, attempts: 3);
    }

    private function claim(): ?stdClass
    {
        return DB::transaction(function () {
            $p = DB::table('payments')
                ->where('id', $this->paymentId)
                ->lockForUpdate()
                ->first();

            if (! $p || ! in_array($p->status, ['pending', 'checking'], true)
                || CarbonImmutable::parse($p->next_attempt_at)->isFuture()) {
                return null;
            }

            $now = CarbonImmutable::now();
            $expires = CarbonImmutable::parse($p->quote_expires_at);
            if ($p->status === 'pending' && $now->gte($expires)) {
                // A rollback must leave the payment pending and eligible for a local refund.
                $this->applyResult($p, false);

                return null;
            }

            $next = $now->addMinute()
                ->startOfSecond();
            if (! BankClient::isConfigured()) {
                // Keep unsubmitted payments pending while the bank is unavailable.
                DB::table('payments')
                    ->where('id', $p->id)
                    ->update([
                        'dispatch_until' => null,
                        'dispatch_token' => null,
                        'next_attempt_at' => $p->status === 'pending' ? min($expires, $next) : $next,
                    ]);
                Log::warning('Не настроено подключение к банку.', ['payment_id' => $p->id]);

                return null;
            }

            // Keep the original status to choose POST or GET after the transaction commits.
            $p->attempt_no++;
            $p->next_attempt_at = $next;
            DB::table('payments')
                ->where('id', $p->id)
                ->update([
                    'status' => 'checking',
                    'attempt_no' => $p->attempt_no,
                    'first_attempt_at' => $p->first_attempt_at ?? $now,
                    'next_attempt_at' => $next,
                    'dispatch_until' => null,
                    'dispatch_token' => null,
                ]);

            return $p;
        }, attempts: 3);
    }

    private function finish(stdClass $snapshot, bool $paid): void
    {
        DB::transaction(function () use ($snapshot, $paid) {
            $p = DB::table('payments')
                ->where('id', $snapshot->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($p->status !== 'checking' || $p->attempt_no !== $snapshot->attempt_no) {
                return; // A newer attempt owns this payment or has already completed it.
            }

            $this->applyResult($p, $paid);
        }, attempts: 3);
    }

    // Both callers hold the payment lock. Lock the deal and account in the same order.
    private function applyResult(stdClass $p, bool $paid): void
    {
        $deal = DB::table('deals')
            ->where('id', $p->deal_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($deal->status !== 'pending' || $deal->importer_id !== $p->importer_id
            || $deal->quote_id !== $p->quote_id || $deal->total_kopecks !== $p->total_kopecks
            || $deal->amount_fen !== $p->amount_fen || $deal->beneficiary_ref !== $p->beneficiary_ref) {
            throw new RuntimeException('Сделка изменилась во время перевода. Нужна сверка.');
        }

        $cost = (int) $p->total_kopecks;
        $changed = DB::table('importer_accounts')
            ->where('user_id', $p->importer_id)
            ->where('reserved_kopecks', '>=', $cost)
            ->incrementEach([
                'reserved_kopecks' => -$cost,
                'available_kopecks' => $paid ? 0 : $cost,
            ]);
        if ($changed !== 1) {
            throw new RuntimeException('Резерв расходится с суммой платежа. Нужна сверка.');
        }

        $status = $paid ? 'paid' : 'failed';
        DB::table('payments')
            ->where('id', $p->id)
            ->update([
                'status' => $status,
                'finished_at' => now(),
                'next_attempt_at' => null,
                'dispatch_until' => null,
                'dispatch_token' => null,
            ]);

        DB::table('deals')
            ->where('id', $p->deal_id)
            ->update(['status' => $status]);

        if ($paid) {
            // ExporterPaid implements ShouldDispatchAfterCommit.
            event(new ExporterPaid($p->id, (int) $p->deal_id));
        }
    }
}
