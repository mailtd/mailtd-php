<?php

declare(strict_types=1);

namespace MailTd\Internal;

use JsonException;
use MailTd\Exception\ProtocolException;
use SensitiveParameter;

/** @internal */
final class Json
{
    public static function object(#[SensitiveParameter] string $body): array
    {
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw new ProtocolException('Invalid JSON response', previous: $error);
        }

        if (!is_array($data) || !str_starts_with(ltrim($body), '{')) {
            throw new ProtocolException('Expected a JSON object');
        }

        return $data;
    }

    /** @return list<array<string, mixed>> */
    public static function rows(array $response, string $key): array
    {
        $rows = $response[$key] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new ProtocolException("Expected a list in $key");
        }

        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new ProtocolException("Expected objects in $key");
            }
        }

        return $rows;
    }

    public static function requiredString(#[SensitiveParameter] array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new ProtocolException("Missing or invalid $key");
        }

        return $value;
    }
}
