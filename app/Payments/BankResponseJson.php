<?php

declare(strict_types=1);

namespace App\Payments;

use JsonException;
use stdClass;

final class BankResponseJson
{
    public static function decode(string $json): ?stdClass
    {
        try {
            $response = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! $response instanceof stdClass) {
            return null;
        }

        // Each colon outside a string in valid JSON introduces one object member.
        // Duplicate names, including escaped equivalents, lose members in json_decode.
        return self::countSeparators($json) === self::countMembers($response) ? $response : null;
    }

    private static function countSeparators(string $json): int
    {
        $count = 0;
        $inString = false;
        $length = strlen($json);
        for ($i = 0; $i < $length; $i++) {
            if ($inString && $json[$i] === '\\') {
                $i++; // Skip the escaped character, including a quote or backslash.
            } elseif ($json[$i] === '"') {
                $inString = ! $inString;
            } elseif (! $inString && $json[$i] === ':') {
                $count++;
            }
        }

        return $count;
    }

    private static function countMembers(stdClass|array $value): int
    {
        $count = $value instanceof stdClass ? count((array) $value) : 0;
        foreach ($value as $child) {
            if ($child instanceof stdClass || is_array($child)) {
                $count += self::countMembers($child);
            }
        }

        return $count;
    }
}
