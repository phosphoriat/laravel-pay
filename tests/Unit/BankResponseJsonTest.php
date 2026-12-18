<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Payments\BankResponseJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BankResponseJsonTest extends TestCase
{
    #[DataProvider('invalidResponses')]
    public function test_rejects_an_invalid_or_ambiguous_response(string $json): void
    {
        $this->assertNull(BankResponseJson::decode($json));
    }

    public static function invalidResponses(): iterable
    {
        yield 'malformed' => ['{"status": "settled"'];
        yield 'top-level list' => ['[{"status":"settled"}]'];
        yield 'top-level scalar' => ['"settled"'];
        yield 'same value twice' => ['{"status":"settled","status":"settled"}'];
        yield 'escaped name' => ['{"status":"settled","st\u0061tus":"rejected"}'];
        yield 'nested object' => ['{"meta":{"a":1,"a":2}}'];
        yield 'object in a list' => ['{"meta":[{"a":1,"\u0061":null}]}'];
        yield 'overwritten object' => ['{"meta":{"a":1},"meta":{}}'];
    }

    public function test_accepts_quoted_punctuation_and_repeated_names_in_separate_objects(): void
    {
        $json = <<<'JSON'
        {
            "status": "settled",
            "detail": "\"status\":\"rejected\" \\",
            "meta": [{"key:1": true}, {"key\u003a1": false}],
            "nested": {"status": "pending", "0": [null, 1, "x:y"]}
        }
        JSON;

        $this->assertEquals(json_decode($json, flags: JSON_THROW_ON_ERROR), BankResponseJson::decode($json));
    }
}
