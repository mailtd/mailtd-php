<?php

declare(strict_types=1);

namespace MailTd\Internal;

use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;
use SensitiveParameter;

/** @internal Inline proof for guest mailbox creation. */
final class ProofOfWork
{
    private const MAX_DIFFICULTY = 23;
    private const MAX_STEP_UPS = 3;

    public static function create(Transport $http, string $address, #[SensitiveParameter] string $password): array
    {
        $difficulty = 15;
        $tokens = [];
        while (true) {
            $pow = self::solve($address, $difficulty);
            if ($tokens !== []) {
                $pow['token'] = end($tokens);
            }
            $response = $http->write('POST', ['accounts'], compact('address', 'password', 'pow'), status: $status);
            $token = $response['token'] ?? null;
            if (!is_string($token) || !Transport::validToken($token) || in_array($token, $tokens, true)) {
                throw new ProtocolException('Invalid mailbox response token');
            }
            if (($response['status'] ?? null) !== 'retry') {
                return $response;
            }

            // Only an explicit step-up confirms the previous POST did not create a mailbox.
            $next = $response['required_difficulty'] ?? null;
            if ($status !== 200 || array_key_exists('id', $response) || array_key_exists('address', $response)
                || !is_int($next) || $next <= $difficulty || $next > self::MAX_DIFFICULTY) {
                throw new ProtocolException('Invalid mailbox proof challenge');
            }
            if (count($tokens) >= self::MAX_STEP_UPS) {
                throw new ProtocolException('Mailbox proof challenge limit reached');
            }
            $difficulty = $next;
            $tokens[] = $token;

            // The challenge counts against the one-second mailbox creation window.
            if (time_nanosleep(1, 0) !== true) {
                throw new TransportException('Mailbox proof wait interrupted');
            }
        }
    }

    private static function solve(string $address, int $difficulty): array
    {
        $timestamp = time();
        $prefix = strtolower(trim($address)) . $timestamp;
        // Compare the first 32 bits as an unsigned big-endian integer.
        $target = pack('N', 1 << (32 - $difficulty));
        for ($nonce = 0; ; ++$nonce) {
            if ($nonce % 4096 === 0 && connection_aborted()) {
                throw new TransportException('Mailbox proof cancelled');
            }
            if (strncmp(hash('sha256', $prefix . $nonce, true), $target, 4) < 0) {
                return ['t' => $timestamp, 'n' => (string) $nonce, 'd' => $difficulty];
            }
        }
    }
}
