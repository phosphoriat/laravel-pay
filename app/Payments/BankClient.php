<?php

declare(strict_types=1);

namespace App\Payments;

use App\Enums\BankResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LogicException;
use stdClass;

// Verify these example endpoints and response semantics against the bank's API.
final class BankClient
{
    public static function isConfigured(): bool
    {
        $url = config('exporter.url');
        $token = config('exporter.token');

        return is_string($url) && str_starts_with($url, 'https://')
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && ! str_contains($url, '?') && ! str_contains($url, '#')
            && is_string($token) && filled($token);
    }

    public function submit(stdClass $payment): BankResult
    {
        return $this->request($payment, true);
    }

    public function status(stdClass $payment): BankResult
    {
        return $this->request($payment, false);
    }

    private function request(stdClass $p, bool $submit): BankResult
    {
        if (! self::isConfigured()) {
            throw new LogicException('Не настроено подключение к банку.');
        }

        $payload = [
            'reference' => $p->id,
            'quote_id' => $p->quote_id,
            'amount_fen' => (int) $p->amount_fen,
            'total_kopecks' => (int) $p->total_kopecks,
            'beneficiary_ref' => $p->beneficiary_ref,
        ];
        $http = Http::baseUrl(config('exporter.url'))
            ->withToken(config('exporter.token'))
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(3)
            ->timeout(8);

        try {
            $response = $submit
                ? $http
                    ->withHeaders(['Idempotency-Key' => $p->id])
                    ->post('/transfers', $payload)
                : $http->get('/transfers/'.$p->id);
        } catch (ConnectionException) {
            return BankResult::UNCONFIRMED;
        }

        $reply = $response->successful() ? BankResponseJson::decode($response->body()) : null;
        if (! $reply || ($reply->reference ?? null) !== $p->id) {
            return BankResult::UNCONFIRMED;
        }

        $result = match ($reply->status ?? null) {
            'settled' => BankResult::SETTLED,
            'rejected' => BankResult::REJECTED, // Final for the entire idempotency key.
            'not_found' => $submit ? BankResult::UNCONFIRMED : BankResult::NOT_FOUND,
            default => BankResult::UNCONFIRMED,
        };
        if ($result === BankResult::UNCONFIRMED) {
            return $result;
        }

        foreach ($payload as $key => $expected) {
            // A missing transfer may omit terms, but any returned terms must match.
            if ($result === BankResult::NOT_FOUND && ! property_exists($reply, $key)) {
                continue;
            }

            if (($reply->$key ?? null) !== $expected) {
                Log::error('Условия перевода в ответе банка не совпадают.', ['payment_id' => $p->id]);

                return BankResult::UNCONFIRMED;
            }
        }

        return $result;
    }
}
