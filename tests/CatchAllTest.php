<?php

declare(strict_types=1);

namespace MailTd\Tests;

use InvalidArgumentException;
use MailTd\Exception\ProtocolException;

final class CatchAllTest extends HttpTestCase
{
    public function testInjectAndRetrieveThatExactMessage(): void
    {
        $testing = $this->client([
            [200, ['domains' => [
                ['domain' => 'custom.test', 'is_hosted_subdomain' => false, 'status' => 'active'],
                ['domain' => 'mx.test', 'is_hosted_subdomain' => true, 'status' => 'active'],
            ]]],
            [200, ['id' => 'm', 'status' => 'ok']],
            [200, ['id' => 'm', 'text_plain' => '你好']],
        ])->catchAll;

        $domain = $testing->activeHostedDomain()['domain'];
        $sent = $testing->injectEmail($domain, 'qa+1', 'app@example.com', 'Test', text: '你好');
        $mail = $testing->message($domain, $sent['id'])->get();
        self::assertSame('你好', $mail['text_plain']);
        $this->request('GET', '/domains');
        $body = $this->payload('POST', '/domains/mx.test/inboxes/qa%2B1');
        self::assertSame(['from' => 'app@example.com', 'subject' => 'Test', 'text' => '你好'], $body);
        $this->request('GET', '/domains/mx.test/messages/m');
    }

    public function testRawInjectionPreservesBinaryDataAndDropHasNoId(): void
    {
        $testing = $this->client([[200, ['status' => 'dropped', 'dropped' => true]]])->catchAll;
        $source = "Subject: Test\r\n\r\n\x00\xff";
        $receipt = $testing->injectRawEmail('mx.test', 'qa', $source);
        self::assertTrue($receipt['dropped']);
        self::assertArrayNotHasKey('id', $receipt);
        $request = $this->request('POST', '/domains/mx.test/inboxes/qa');
        self::assertSame('message/rfc822', $request['headers']['content-type']);
        self::assertSame($source, $request['body']);
    }

    public function testMissingStoredMessageIdIsAnError(): void
    {
        $testing = $this->client([[200, ['status' => 'ok']]])->catchAll;
        $this->expectException(ProtocolException::class);
        $testing->injectRawEmail('mx.test', 'qa', 'example');
    }

    public function testServerWaitAndCursorPaginationPreserveFalseAndZero(): void
    {
        $testing = $this->client([
            [200, ['msgs' => []]],
            [200, ['msgs' => [['id' => 'm']], 'next_cursor' => 'next']],
        ])->catchAll;
        self::assertNull($testing->waitForEmail('private', 'qa', 60));
        $page = $testing->listMessages('private', cursor: 'a+b/=', full: false, tag: '0');
        self::assertSame('next', $page['next_cursor']);
        $this->request('GET', '/domains/private/inboxes/qa?limit=1&wait=60s');
        $this->request('GET', '/domains/private/inboxes/*?cursor=a%2Bb%2F%3D&full=false&tag=0');
    }

    public function testLoadTestStopUsesOriginalSessionId(): void
    {
        $testing = $this->client([
            [200, ['session_id' => 's+1']],
            [200, ['active' => true]],
            [200, ['stopped' => true]],
        ])->catchAll;
        $test = $testing->startLoadTest('mx.test', 5);
        self::assertTrue($testing->loadTestStatus('mx.test')['active']);
        self::assertTrue($testing->stopLoadTest('mx.test', $test['session_id'])['stopped']);
        self::assertSame(['duration_minutes' => 5], $this->payload('POST', '/domains/mx.test/load-test/start'));
        $this->request('GET', '/domains/mx.test/load-test/status');
        $this->request('POST', '/domains/mx.test/load-test/stop?session_id=s%2B1');
    }

    public function testAmbiguousOperationsFailBeforeAnyRequest(): void
    {
        $client = $this->client([]);
        $testing = $client->catchAll;
        foreach ([
            fn () => $testing->deleteInbox('mx.test', '*'),
            fn () => $testing->listMessages('private', cursor: 'n', skip: 0),
            fn () => $testing->waitForEmail('private', 'qa', 61),
            fn () => $testing->injectRawEmail('private', 'qa', 'test'),
            fn () => $testing->stopLoadTest('mx.test', ' '),
            fn () => $client->workspace->inviteMember('qa@example.com', 'owner'),
            fn () => $client->tokens->createScoped('ci', 'viewer'),
            fn () => $client->mailboxes->delete('..'),
        ] as $call) {
            try {
                $call();
                self::fail('Invalid input accepted');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testWebhookUpdatesDistinguishOmittedAndNullValues(): void
    {
        $hooks = $this->client(array_fill(0, 4, [200, '{}']))->webhooks;
        $hooks->update('w', ['enabled' => false]);
        $hooks->update('w', ['domain_id' => null]);
        $hooks->rotateInboundSecret('h');
        $hooks->rotateInboundSecret('h', 'example');

        self::assertSame(['enabled' => false], $this->payload('PUT', '/webhooks/w'));
        self::assertSame(['domain_id' => null], $this->payload('PUT', '/webhooks/w'));
        self::assertSame('', $this->request('POST', '/inbound-endpoints/h/rotate')['body']);
        self::assertSame(['signing_secret' => 'example'], $this->payload('POST', '/inbound-endpoints/h/rotate'));
    }

    public function testRoleScopeAndDomainRulesAreIndependent(): void
    {
        $client = $this->client(array_fill(0, 3, [200, '{}']));
        $client->workspace->updateMemberRole('a', 'viewer');
        $client->tokens->createScoped('ci', 'read');
        $client->catchAll->rules('mx.test')->disable('r');

        self::assertSame(['role' => 'viewer'], $this->payload('PATCH', '/team/members/a'));
        self::assertSame([
            'name' => 'ci',
            'access_mode' => 'catchall_scoped',
            'scope' => 'read',
        ], $this->payload('POST', '/tokens'));
        $this->request('POST', '/domains/mx.test/rules/r/disable');
    }
}
