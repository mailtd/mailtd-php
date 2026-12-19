<?php

declare(strict_types=1);

namespace MailTd\Tests;

use MailTd\Client;
use MailTd\Exception\ApiException;
use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;

final class TransportTest extends HttpTestCase
{
    private const BUSY = [503, 'busy', ['Retry-After' => '0']];

    public function testDebugOutputRedactsTokenAndApiRootIsNormalized(): void
    {
        $this->client([[200, ['domains' => []]]]);
        $client = new Client('td_test', $this->baseUrl . '/api/v2/api/v2/');
        self::assertStringNotContainsString('td_test', print_r($client, true));
        self::assertSame([], $client->mailboxes->listSystemDomains());
        $this->request('GET', '/system-domains');
    }

    public function testFinalRejectionKeepsRequestIdAndRateLimitHint(): void
    {
        $client = $this->client([
            self::BUSY,
            [429, ['error' => 'rate_limited', 'details' => ['limit' => 5]], [
                'X-Request-Id' => 'req-1',
                'RateLimit-Reset' => '1',
            ]],
        ], maxRetries: 1);
        try {
            $client->mailboxes->me();
            self::fail('Expected API rejection');
        } catch (ApiException $error) {
            self::assertSame(429, $error->status);
            self::assertSame('rate_limited', $error->errorCode);
            self::assertSame(5, $error->details['limit']);
            self::assertSame('req-1', $error->requestId);
            self::assertSame(1.0, $error->retryAfter);
        }

        $this->request('GET', '/user/me');
        $this->request('GET', '/user/me');
    }

    public function testWritesDeletingReadsPollsAndStreamsAreNotRetried(): void
    {
        $client = $this->client(array_fill(0, 5, self::BUSY));
        $testing = $client->catchAll;
        foreach ([
            fn () => $client->mailboxes->delete('a'),
            fn () => $testing->message('private', 'm')->readAndDelete(),
            fn () => $testing->listMessages('private', deleteAfter: '10s'),
            fn () => $client->mailboxes->waitForEmail('a'),
            fn () => $testing->streamMessages('private', static fn () => self::fail('Unexpected mail')),
        ] as $call) {
            try {
                $call();
                self::fail('Expected HTTP 503');
            } catch (ApiException $error) {
                self::assertSame(503, $error->status);
            }
        }

        $this->request('DELETE', '/accounts/a');
        $this->request('GET', '/domains/private/messages/m?delete=0s');
        $this->request('GET', '/domains/private/inboxes/*?delete=10s');
        $this->request('GET', '/accounts/a/messages?page=1');
        $this->request('GET', '/domains/private/stream');
    }

    public function testNoRedirectOrLongBackoffOnProxyErrors(): void
    {
        $client = $this->client([
            [302, '', ['Location' => '/other']],
            [503, '<html>busy</html>', ['Retry-After' => '120']],
        ]);
        foreach ([302, 503] as $status) {
            try {
                $client->workspace->plan();
                self::fail('Expected API error');
            } catch (ApiException $error) {
                self::assertSame($status, $error->status);
                self::assertSame("http_$status", $error->errorCode);
                self::assertStringNotContainsString('<html>', $error->getMessage());
            }
        }
    }

    public function testDisconnectAfterWriteDoesNotReplayMutation(): void
    {
        $client = $this->client([null, [200, ['workspace_plan' => 'plus']]]);
        try {
            $client->mailboxes->delete('a');
            self::fail('Expected transport failure');
        } catch (TransportException) {
            self::assertSame('plus', $client->workspace->plan()['workspace_plan']);
        }
        $this->request('DELETE', '/accounts/a');
        $this->request('GET', '/billing/plan');
    }

    public function testEmptyFileIsDifferentFromMissingContent(): void
    {
        $message = $this->client([[200, ''], [204, '']])->catchAll->message('private', 'm');
        self::assertSame('', $message->downloadAttachment('a/b'));
        $this->request('GET', '/domains/private/messages/m/attachments/a%2Fb');
        $this->expectException(ProtocolException::class);
        $message->raw();
    }
}
