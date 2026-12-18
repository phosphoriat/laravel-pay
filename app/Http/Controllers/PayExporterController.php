<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Payments\BankClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PayExporterController
{
    public function __invoke(Request $request, string|int $deal): JsonResponse
    {
        $deal = filter_var(ltrim((string) $deal, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($deal === false, 404);

        $userId = (int) $request->user()
            ->getAuthIdentifier();
        $quoteId = $request->validate(['quote_id' => ['required', 'uuid']])['quote_id'];

        $payment = DB::transaction(function () use ($deal, $userId, $quoteId) {
            // Reload the deal under a row lock and verify ownership.
            $row = DB::table('deals')
                ->where('id', $deal)
                ->where('importer_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            $existing = DB::table('payments')
                ->where('deal_id', $deal)
                ->first();

            if ($existing) {
                abort_if(strcasecmp($existing->quote_id, $quoteId) !== 0, 409, 'У сделки уже есть другой платёж.');

                return $existing; // Honor retries even after the quote expires.
            }

            abort_if($row->status !== 'unpaid' || strcasecmp($row->quote_id, $quoteId) !== 0, 409,
                'Проверьте статус сделки и подтвердите актуальную цену.');

            $cost = (int) $row->total_kopecks;
            abort_if($cost <= 0 || $row->amount_fen <= 0 || blank($row->beneficiary_ref), 422,
                'Некорректные условия перевода.');

            abort_unless(BankClient::isConfigured(), 503, 'Подключение к банку не настроено.');

            // The UPDATE locks the account so two payments cannot spend the same funds.
            $changed = DB::table('importer_accounts')
                ->where('user_id', $userId)
                ->where('available_kopecks', '>=', $cost)
                ->incrementEach([
                    'available_kopecks' => -$cost,
                    'reserved_kopecks' => $cost,
                ]);
            abort_unless($changed === 1, 422, 'Недостаточно средств.');

            // If the quote expired while waiting for the account lock, abort to roll back the UPDATE.
            abort_if(CarbonImmutable::parse($row->quote_expires_at)->lte(now()), 409,
                'Срок котировки истёк. Подтвердите новую цену.');

            $id = (string) Str::uuid();
            DB::table('payments')
                ->insert([
                    'id' => $id,
                    'deal_id' => $deal,
                    'importer_id' => $userId,
                    'quote_id' => $row->quote_id,
                    'total_kopecks' => $cost,
                    'amount_fen' => $row->amount_fen,
                    'beneficiary_ref' => $row->beneficiary_ref,
                    'quote_expires_at' => $row->quote_expires_at,
                    'status' => 'pending',
                    'created_at' => now(),
                    'next_attempt_at' => now(),
                ]);

            DB::table('deals')
                ->where('id', $deal)
                ->update(['status' => 'pending']);

            return (object) ['id' => $id, 'status' => 'pending'];
        }, attempts: 3);

        $finished = in_array($payment->status, ['paid', 'failed'], true);

        return response()->json([
            'payment_id' => $payment->id,
            'status' => $payment->status,
        ], $finished ? 200 : 202);
    }
}
