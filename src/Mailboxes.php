<?php

declare(strict_types=1);

namespace MailTd;

use InvalidArgumentException;
use MailTd\Exception\ProtocolException;
use MailTd\Internal\Json;
use MailTd\Internal\ProofOfWork;
use MailTd\Internal\Transport;
use SensitiveParameter;

/** Personal mailboxes, including mail on the owner's verified domains. */
final readonly class Mailboxes
{
    /** @internal */
    public function __construct(private Transport $http)
    {
    }

    /** @return list<array{domain: string, id?: string, default?: bool, pro_only?: bool, sort_order?: int}> */
    public function listSystemDomains(): array
    {
        return $this->systemDomains(retry: true);
    }

    private function systemDomains(bool $retry): array
    {
        $domains = Json::rows($this->http->get(['system-domains'], retry: $retry), 'domains');
        $public = array_flip(['id', 'domain', 'default', 'pro_only', 'sort_order']);
        foreach ($domains as $index => $item) {
            Json::requiredString($item, 'domain');
            $domains[$index] = array_intersect_key($item, $public);
        }

        return $domains;
    }

    private static function quickPassword(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $last = strlen($alphabet) - 1;
        do {
            $password = '';
            for ($i = 0; $i < 6; $i++) {
                $password .= $alphabet[random_int(0, $last)];
            }
        } while (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password));

        return $password;
    }

    /** @internal */
    public function quick(): array
    {
        $guest = $this->http->isGuest();
        $domain = null;
        foreach ($this->systemDomains(retry: false) as $item) {
            $name = strtolower(trim($item['domain']));
            if ($name === '' || ($guest && ($item['pro_only'] ?? false))) {
                continue;
            }
            if (($item['default'] ?? false) === true) {
                $domain = $name;
                break;
            }
            $domain ??= $name;
        }
        if ($domain === null) {
            throw new ProtocolException('No available system domain');
        }

        $address = bin2hex(random_bytes(10)) . '@' . $domain;
        $password = self::quickPassword();
        $session = $guest
            ? self::session(ProofOfWork::create($this->http, $address, $password))
            : $this->create($address, $password);
        if ($session['address'] !== $address || trim($session['id']) === '' || !Transport::validToken($session['token'])) {
            throw new ProtocolException('Invalid mailbox creation response');
        }

        return ['id' => $session['id'], 'address' => $address, 'token' => $session['token'], 'password' => $password];
    }

    /** Only include verified custom domains. Never expose DNS verification secrets here. */
    public function listAvailableDomains(): array
    {
        $domains = $this->listSystemDomains();
        if (!$this->http->personal) {
            return $domains;
        }

        $user = $this->me();
        if (($user['status'] ?? null) !== 'active' || ($user['downgraded'] ?? null) !== false) {
            return $domains;
        }

        $seen = array_fill_keys(array_map('strtolower', array_column($domains, 'domain')), true);
        foreach (Json::rows($this->listCustomDomains(), 'domains') as $item) {
            if (($item['verify_status'] ?? null) !== 'verified') {
                continue;
            }
            $name = strtolower(Json::requiredString($item, 'domain'));
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                $domains[] = array_intersect_key($item, ['id' => true, 'domain' => true]) + ['custom' => true];
            }
        }

        return $domains;
    }

    public function create(string $address, #[SensitiveParameter] string $password): array
    {
        return $this->credentials('accounts', $address, $password);
    }

    public function exchangeToken(string $address, #[SensitiveParameter] string $password): array
    {
        return $this->credentials('token', $address, $password);
    }

    private function credentials(string $endpoint, string $address, #[SensitiveParameter] string $password): array
    {
        if (trim($address) === '' || $password === '') {
            throw new InvalidArgumentException('Supply a mailbox address and password');
        }

        return self::session($this->http->write('POST', [$endpoint], compact('address', 'password')));
    }

    private static function session(#[SensitiveParameter] array $response): array
    {
        if (($response['status'] ?? null) === 'retry') {
            throw new ProtocolException('Unexpected mailbox proof challenge');
        }
        Json::requiredString($response, 'id');
        Json::requiredString($response, 'address');
        Json::requiredString($response, 'token');

        return $response;
    }

    public function get(string $accountId): array
    {
        return $this->http->get(['accounts', $accountId]);
    }

    public function delete(string $accountId): void
    {
        $this->http->noContent('DELETE', ['accounts', $accountId]);
    }

    public function resetPassword(string $accountId, #[SensitiveParameter] string $password): array
    {
        if ($password === '') {
            throw new InvalidArgumentException('Supply a mailbox password');
        }

        return $this->http->write('PUT', ['accounts', $accountId, 'reset-password'], ['password' => $password]);
    }

    public function listMessages(string $accountId, int $page = 1): array
    {
        if ($page < 1) {
            throw new InvalidArgumentException('Pages start at 1');
        }

        $result = $this->http->get(['accounts', $accountId, 'messages'], ['page' => $page]);
        Json::rows($result, 'messages');

        return $result;
    }

    /** Poll page one every two seconds. Only successful empty reads can produce null. */
    public function waitForEmail(string $accountId, float $timeout = 60.0): ?array
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('Expected a positive timeout');
        }

        $deadline = hrtime(true) / 1e9 + $timeout;
        while (($remaining = $deadline - hrtime(true) / 1e9) > 0) {
            $page = $this->http->get(
                ['accounts', $accountId, 'messages'],
                ['page' => 1],
                timeout: min($remaining, $this->http->timeout),
                retry: false,
            );
            $messages = Json::rows($page, 'messages');
            if ($messages !== []) {
                return $messages[0];
            }

            $remaining = max(0, $deadline - hrtime(true) / 1e9);
            usleep((int) (min(2, $remaining) * 1_000_000));
        }

        return null;
    }

    public function getMessage(string $accountId, string $messageId): array
    {
        return $this->http->get(['accounts', $accountId, 'messages', $messageId]);
    }

    public function getSource(string $accountId, string $messageId): string
    {
        return $this->http->download(['accounts', $accountId, 'messages', $messageId, 'source'], 'message/rfc822');
    }

    public function downloadAttachment(string $accountId, string $messageId, int $index): string
    {
        if ($index < 0) {
            throw new InvalidArgumentException('Expected a nonnegative attachment index');
        }

        return $this->http->download(['accounts', $accountId, 'messages', $messageId, 'attachments', (string) $index]);
    }

    public function markRead(string $accountId, string $messageId): void
    {
        $this->http->noContent('PUT', ['accounts', $accountId, 'messages', $messageId, 'read']);
    }

    /** @param array<int, string> $ids */
    public function markManyRead(string $accountId, array $ids): array
    {
        if (!array_is_list($ids) || count($ids) < 1 || count($ids) > 200) {
            throw new InvalidArgumentException('Supply a list of 1 to 200 message IDs');
        }

        return $this->http->write('PUT', ['accounts', $accountId, 'messages', 'read'], ['ids' => $ids]);
    }

    public function markAllRead(string $accountId): array
    {
        return $this->http->write('PUT', ['accounts', $accountId, 'messages', 'read'], ['all' => true]);
    }

    public function deleteMessage(string $accountId, string $messageId): void
    {
        $this->http->noContent('DELETE', ['accounts', $accountId, 'messages', $messageId]);
    }

    public function clearMessages(string $accountId): array
    {
        return $this->http->write('DELETE', ['accounts', $accountId, 'messages']);
    }

    public function me(): array
    {
        return $this->http->get(['user', 'me']);
    }

    public function listAccounts(?string $cursor = null, ?string $search = null): array
    {
        return $this->http->get(['user', 'accounts'], ['cursor' => $cursor, 'q' => $search]);
    }

    public function history(?string $cursor = null, ?string $search = null, ?int $pageSize = null): array
    {
        return $this->http->get(['history', 'mailboxes'], [
            'cursor' => $cursor,
            'q' => $search,
            'page_size' => $pageSize,
        ]);
    }

    public function switchHistoryMailbox(string $accountId): array
    {
        return self::session($this->http->write('POST', ['history', 'mailboxes', $accountId, 'switch']));
    }

    public function listCustomDomains(): array
    {
        return $this->http->get(['user', 'domains']);
    }

    public function addCustomDomain(string $domain): array
    {
        return $this->http->write('POST', ['user', 'domains'], ['domain' => $domain]);
    }

    public function verifyCustomDomain(string $id): array
    {
        return $this->http->write('POST', ['user', 'domains', $id, 'verify']);
    }

    public function deleteCustomDomain(string $id): void
    {
        $this->http->noContent('DELETE', ['user', 'domains', $id]);
    }
}
