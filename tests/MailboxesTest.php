<?php

declare(strict_types=1);

namespace MailTd\Tests;

use MailTd\Exception\ProtocolException;

final class MailboxesTest extends HttpTestCase
{
    public function testOnlyEligibleDomainsAreReturnedWithoutVerificationSecrets(): void
    {
        $client = $this->client([
            [200, ['domains' => [['domain' => 'mx.test', 'default' => true]]]],
            [200, ['status' => 'active', 'downgraded' => false]],
            [200, ['domains' => [
                ['domain' => 'MX.test', 'verify_status' => 'verified'],
                ['domain' => 'pending.test', 'verify_status' => 'pending'],
                ['domain' => 'mine.test', 'verify_status' => 'verified', 'verify_token' => 'private'],
            ]]],
        ]);

        self::assertSame([
            ['domain' => 'mx.test', 'default' => true],
            ['domain' => 'mine.test', 'custom' => true],
        ], $client->mailboxes->listAvailableDomains());
        $this->request('GET', '/system-domains');
        $this->request('GET', '/user/me');
        $this->request('GET', '/user/domains');
    }

    public function testMailboxTokenDoesNotQueryUserData(): void
    {
        $client = $this->client([[200, ['domains' => []]]], 'mailbox-token');
        self::assertSame([], $client->mailboxes->listAvailableDomains());
        $this->request('GET', '/system-domains', 'mailbox-token');
    }

    public function testDowngradedAccountDoesNotQueryCustomDomains(): void
    {
        $client = $this->client([
            [200, ['domains' => []]],
            [200, ['status' => 'active', 'downgraded' => true]],
        ]);
        self::assertSame([], $client->mailboxes->listAvailableDomains());
        $this->request('GET', '/system-domains');
        $this->request('GET', '/user/me');
    }

    public function testMailboxSessionDoesNotChangeTheCurrentCredential(): void
    {
        $session = ['address' => 'qa-1@mx.test', 'id' => 'a', 'token' => 'mailbox-token'];
        $boxes = $this->client([[201, $session], [200, $session], [200, $session]])->mailboxes;
        $account = $boxes->create($session['address'], 'example-password');
        self::assertSame($session, $account);
        self::assertSame($session, $boxes->exchangeToken($account['address'], 'example-password'));
        self::assertSame($session, $boxes->switchHistoryMailbox($account['id']));
        $input = ['address' => $account['address'], 'password' => 'example-password'];
        self::assertSame($input, $this->payload('POST', '/accounts'));
        self::assertSame($input, $this->payload('POST', '/token'));
        $this->request('POST', '/history/mailboxes/a/switch');
    }

    public function testWaitReadAndDownloadBinaryAttachment(): void
    {
        $bytes = "\x00\xff\r\n";
        $boxes = $this->client([
            [200, ['page' => 1, 'messages' => [['id' => 'm', 'is_read' => false]]]],
            [200, ['id' => 'm', 'subject' => 'Hello']],
            [200, $bytes, ['Content-Type' => 'application/octet-stream']],
            [204, ''],
        ])->mailboxes;
        $mail = $boxes->waitForEmail('a', 3);
        self::assertFalse($mail['is_read']);
        self::assertSame('Hello', $boxes->getMessage('a', $mail['id'])['subject']);
        self::assertSame($bytes, $boxes->downloadAttachment('a', 'm', 0));
        $boxes->markRead('a', 'm');
        $this->request('GET', '/accounts/a/messages?page=1');
        $this->request('GET', '/accounts/a/messages/m');
        $this->request('GET', '/accounts/a/messages/m/attachments/0');
        $this->request('PUT', '/accounts/a/messages/m/read');
    }

    public function testMissingListIsNotAnEmptyInbox(): void
    {
        $boxes = $this->client([[200, ['page' => 1]]])->mailboxes;
        $this->expectException(ProtocolException::class);
        $boxes->waitForEmail('a');
    }
}
