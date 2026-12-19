<?php

declare(strict_types=1);

namespace MailTd\Tests;

use InvalidArgumentException;
use MailTd\Client;
use MailTd\Exception\ApiException;
use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;

final class QuickTest extends HttpTestCase
{
    private const DOMAINS = [200, ['domains' => [
        ['domain' => 'first.test'],
        ['domain' => 'MX.test', 'default' => true],
    ]]];
    private const SESSION = ['id' => 'a', 'address' => '{address}', 'token' => 'mailbox-token'];
    private const CHALLENGE = ['status' => 'retry', 'required_difficulty' => 16, 'token' => 'step-1'];

    public function testGuestSolvesProofAndReadsWithSeparateMailboxToken(): void
    {
        $client = $this->client([
            self::DOMAINS,
            [201, self::SESSION + ['suggested_next_difficulty' => 22]],
            [200, ['messages' => []]],
            self::DOMAINS,
        ], null);

        $start = time();
        $mailbox = $client->quick();
        $this->request('GET', '/system-domains', null);
        $body = $this->payload('POST', '/accounts', null);
        self::assertSame(['address', 'password', 'pow'], array_keys($body));
        self::assertMatchesRegularExpression('/^[a-f0-9]{20}@mx\.test$/D', $body['address']);
        self::assertMatchesRegularExpression('/^(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])[A-Za-z0-9]{6}$/D', $body['password']);
        self::assertGreaterThanOrEqual($start, $body['pow']['t']);
        self::assertLessThanOrEqual(time(), $body['pow']['t']);
        self::assertArrayNotHasKey('token', $body['pow']);
        self::assertProof($body, 15);
        self::assertSame([
            'id' => 'a', 'address' => $body['address'], 'token' => 'mailbox-token', 'password' => $body['password'],
        ], $mailbox);

        $reader = new Client($mailbox['token'], $this->baseUrl);
        $reader->mailboxes->listMessages($mailbox['id']);
        $this->request('GET', '/accounts/a/messages?page=1', 'mailbox-token');
        $client->mailboxes->listSystemDomains();
        $this->request('GET', '/system-domains', null);
    }

    private static function assertProof(array $body, int $difficulty): void
    {
        $proof = $body['pow'];
        self::assertSame($difficulty, $proof['d']);
        self::assertIsInt($proof['t']);
        self::assertMatchesRegularExpression('/^[0-9]+$/D', $proof['n']);
        $hash = hash('sha256', strtolower(trim($body['address'])) . $proof['t'] . $proof['n'], true);
        for ($bit = 0; $bit < $difficulty; ++$bit) {
            self::assertSame(0, ord($hash[intdiv($bit, 8)]) & (128 >> ($bit % 8)));
        }
    }

    public function testStepUpWaitsAndReusesOnlyAddressAndPassword(): void
    {
        $client = $this->client([
            [200, ['domains' => [
                ['domain' => 'pro.test', 'default' => true, 'pro_only' => true],
                ['domain' => 'first.test'], ['domain' => 'second.test'],
            ]]],
            [200, self::CHALLENGE + ['expires_at' => time() + 300]],
            [201, self::SESSION],
        ], null);
        $start = hrtime(true);
        $mailbox = $client->quick();
        self::assertGreaterThanOrEqual(1_000_000_000, hrtime(true) - $start);
        $this->request('GET', '/system-domains', null);
        $first = $this->payload('POST', '/accounts', null);
        $next = $this->payload('POST', '/accounts', null);
        self::assertProof($first, 15);
        self::assertProof($next, 16);
        self::assertStringEndsWith('@first.test', $first['address']);
        self::assertSame($first['address'], $next['address']);
        self::assertSame($first['password'], $next['password']);
        self::assertGreaterThan($first['pow']['t'], $next['pow']['t']);
        self::assertArrayNotHasKey('token', $next);
        self::assertSame('step-1', $next['pow']['token']);
        self::assertSame('mailbox-token', $mailbox['token']);
    }

    public function testTokenCreationSkipsProofAndKeepsOriginalCredential(): void
    {
        $client = $this->client([self::DOMAINS, [201, self::SESSION], self::DOMAINS]);
        $mailbox = $client->quick();
        $this->request('GET', '/system-domains');
        self::assertSame([
            'address' => $mailbox['address'], 'password' => $mailbox['password'],
        ], $this->payload('POST', '/accounts'));
        $client->mailboxes->listSystemDomains();
        $this->request('GET', '/system-domains');
    }

    public function testRejectedTokenNeverFallsBackToGuestProof(): void
    {
        $client = $this->client([
            self::DOMAINS, [400, ['error' => 'proof of work required']], [201, self::SESSION],
        ], 'invalid-token');
        try {
            $client->quick();
            self::fail('Expected token rejection');
        } catch (ApiException $error) {
            self::assertSame(400, $error->status);
        }
        $this->request('GET', '/system-domains', 'invalid-token');
        self::assertArrayNotHasKey('pow', $this->payload('POST', '/accounts', 'invalid-token'));
    }

    public function testChallengeTokenCannotBecomeMailboxToken(): void
    {
        $client = $this->client([
            self::DOMAINS, [200, self::CHALLENGE], [201, ['token' => 'step-1'] + self::SESSION],
        ], null);
        $this->expectException(ProtocolException::class);
        $client->quick();
    }

    public static function invalidResponses(): iterable
    {
        yield 'authorized challenge' => [[200, self::CHALLENGE], 'mailbox-token'];
        yield 'created with challenge' => [[201, self::CHALLENGE]];
        foreach ([
            ['id' => null], ['address' => ''], ['token' => ' '], ['token' => 1],
            ['required_difficulty' => 15], ['required_difficulty' => 24], ['required_difficulty' => '16'],
        ] as $fields) {
            yield [[200, $fields + self::CHALLENGE]];
        }
        yield 'missing id' => [[201, ['token' => 't', 'address' => '{address}']]];
        yield 'different address' => [[201, ['address' => 'other@mx.test'] + self::SESSION]];
        yield 'unusable token' => [[201, ['token' => 'Bearer token'] + self::SESSION]];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidResponsesAreNeverReplayed(array $reply, ?string $token = null): void
    {
        $client = $this->client([self::DOMAINS, $reply, [201, self::SESSION]], $token);
        $this->expectException(ProtocolException::class);
        $client->quick();
    }

    public function testFourthChallengeIsRejected(): void
    {
        $replies = [self::DOMAINS];
        foreach ([16, 17, 18, 19] as $difficulty) {
            $replies[] = [200, ['status' => 'retry', 'required_difficulty' => $difficulty, 'token' => "t$difficulty"]];
        }
        $client = $this->client($replies, null);
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('challenge limit');
        $client->quick();
    }

    public static function failures(): iterable
    {
        $busy = [429, ['error' => 'rate_limited'], ['Retry-After' => '0']];
        yield 'domain lookup' => [[$busy, self::DOMAINS, [201, self::SESSION]], ApiException::class];
        yield 'creation' => [[self::DOMAINS, $busy, [201, self::SESSION]], ApiException::class];
        yield 'disconnect' => [[self::DOMAINS, null, [201, self::SESSION]], TransportException::class];
        yield 'no domains' => [[[200, ['domains' => []]]], ProtocolException::class];
    }

    #[DataProvider('failures')]
    public function testFailuresPropagateWithoutRetry(array $replies, string $exception): void
    {
        $this->expectException($exception);
        $this->client($replies, null)->quick();
    }

    public function testInvalidTokensCannotSelectGuestMode(): void
    {
        foreach (['', ' ', 'Bearer td_test', "bad\ntoken"] as $token) {
            try {
                new Client($token);
                self::fail('Invalid token accepted');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('token', $error->getMessage());
            }
        }
    }
}
