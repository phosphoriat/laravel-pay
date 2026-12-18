<?php

declare(strict_types=1);

namespace App\Payments;

use App\Jobs\ProcessPayment;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

final class DispatchDuePayments
{
    public function __invoke(): void
    {
        $queue = Queue::connection();
        $local = $queue instanceof DatabaseQueue
            && $queue->getDatabase() === DB::connection()
            && config("queue.connections.{$queue->getConnectionName()}.table") === 'jobs';

        $token = (string) Str::uuid();
        $batch = DB::transaction(function () use ($queue, $local, $token) {
            $now = now();
            $due = DB::table('payments')
                ->whereIn('status', ['pending', 'checking'])
                ->where('next_attempt_at', '<=', $now)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for update skip locked' : true)
                ->limit(100);

            if ($local) {
                // The foreign key clears automatically when the queue removes a job.
                $ids = $due
                    ->whereNull('queued_job_id')
                    ->orderBy('next_attempt_at')
                    ->orderBy('id')
                    ->pluck('id');

                foreach ($ids as $id) {
                    $jobId = $queue->pushOn('payments', (new ProcessPayment($id, $token))->beforeCommit());
                    DB::table('payments')
                        ->where('id', $id)
                        ->update([
                            'queued_job_id' => $jobId,
                            'dispatch_token' => $token,
                        ]);
                }

                return [];
            }

            // External queues cannot share this transaction. Rotate leased rows to the
            // back of the batch and let a later poll recover a lost dispatch.
            $ids = $due
                ->where(fn ($query) => $query
                    ->whereNull('dispatch_until')
                    ->orWhere('dispatch_until', '<=', $now))
                ->orderByRaw('COALESCE(dispatch_until, next_attempt_at)')
                ->orderBy('id')
                ->pluck('id')
                ->all();

            if ($ids) {
                DB::table('payments')
                    ->whereIn('id', $ids)
                    ->update([
                        'dispatch_until' => $now->addMinute(),
                        'dispatch_token' => $token,
                    ]);
            }

            return $ids;
        }, attempts: 3);

        $failed = [];
        foreach ($batch as $id) {
            try {
                $queue->pushOn('payments', new ProcessPayment($id, $token));
            } catch (Throwable $error) {
                $failed[] = $id;
                $firstError ??= $error;
            }
        }

        if ($failed) {
            // A lost acknowledgement can also mean the job is already running.
            // Never clear a lease taken over by a worker or a newer poll.
            DB::table('payments')
                ->whereIn('id', $failed)
                ->where('dispatch_token', $token)
                ->update(['dispatch_until' => null, 'dispatch_token' => null]);

            throw $firstError;
        }
    }
}
