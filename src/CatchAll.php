<?php

declare(strict_types=1);

namespace MailTd;

use InvalidArgumentException;
use MailTd\Exception\ProtocolException;
use MailTd\Internal\Json;
use MailTd\Internal\Transport;

/** Private testing domains, routing rules, inboxes and SMTP load tests. */
final readonly class CatchAll
{
    /** @internal */
    public function __construct(private Transport $http)
    {
    }

    public function listDomains(): array
    {
        $result = $this->http->get(['domains']);
        Json::rows($result, 'domains');

        return $result;
    }

    public function activeHostedDomain(): ?array
    {
        foreach ($this->listDomains()['domains'] as $domain) {
            if (($domain['is_hosted_subdomain'] ?? null) === true && ($domain['status'] ?? null) === 'active') {
                Json::requiredString($domain, 'domain');

                return $domain;
            }
        }

        return null;
    }

    public function getDomain(string $domain): array
    {
        return $this->http->get(['domains', $domain]);
    }

    public function createDomain(string $domain): array
    {
        return $this->http->write('POST', ['domains'], ['domain' => $domain]);
    }

    public function verifyDomain(string $domain): array
    {
        return $this->http->write('POST', ['domains', $domain, 'verify']);
    }

    /** Changing modes can delete existing mail. */
    public function switchDomainMode(string $domain, string $targetMode): array
    {
        if (!in_array($targetMode, ['catchall', 'mailbox'], true)) {
            throw new InvalidArgumentException('Expected catchall or mailbox');
        }

        return $this->http->write('POST', ['domains', $domain, 'switch-mode'], ['target_mode' => $targetMode]);
    }

    public function deleteDomain(string $domain): array
    {
        return $this->http->write('DELETE', ['domains', $domain]);
    }

    /**
     * Use "private" across domains and "*" across inboxes.
     * Setting deleteAfter schedules deletion of the messages in the response.
     */
    public function listMessages(
        string $domain,
        string $inbox = '*',
        ?string $cursor = null,
        ?int $skip = null,
        ?int $limit = null,
        ?string $sort = null,
        ?bool $decodeSubject = null,
        ?bool $full = null,
        ?string $tag = null,
        ?int $waitSeconds = null,
        ?string $deleteAfter = null,
    ): array {
        if ($cursor !== null && $skip !== null) {
            throw new InvalidArgumentException('Use cursor or skip');
        }
        if ($waitSeconds !== null && ($waitSeconds < 1 || $waitSeconds > 60)) {
            throw new InvalidArgumentException('Wait must be between 1 and 60 seconds');
        }

        $query = [
            'cursor' => $cursor,
            'skip' => $skip,
            'limit' => $limit,
            'sort' => $sort,
            'decode_subject' => $decodeSubject,
            'full' => $full,
            'tag' => $tag,
            'wait' => $waitSeconds !== null ? $waitSeconds . 's' : null,
            'delete' => $deleteAfter,
        ];
        $timeout = $waitSeconds !== null ? max($this->http->timeout, $waitSeconds + 10) : null;
        $result = $this->http->get(['domains', $domain, 'inboxes', $inbox], $query, $timeout);
        Json::rows($result, 'msgs');

        return $result;
    }

    /** A single server-side wait. Existing messages may return immediately. */
    public function waitForEmail(string $domain, string $inbox, int $seconds = 30): ?array
    {
        $page = $this->listMessages($domain, $inbox, limit: 1, waitSeconds: $seconds);

        return $page['msgs'][0] ?? null;
    }

    public function message(string $domain, string $id, ?string $inbox = null): PrivateMessage
    {
        $path = $inbox === null ? ['domains', $domain] : ['domains', $domain, 'inboxes', $inbox];

        return new PrivateMessage($this->http, [...$path, 'messages', $id]);
    }

    public function injectEmail(
        string $domain,
        string $inbox,
        string $from,
        string $subject,
        ?string $text = null,
        ?string $html = null,
        ?array $headers = null,
    ): array {
        $body = compact('from', 'subject', 'text', 'html', 'headers');

        return $this->inject($domain, $inbox, array_filter($body, static fn ($value) => $value !== null));
    }

    public function injectRawEmail(string $domain, string $inbox, string $source): array
    {
        return $this->inject($domain, $inbox, $source);
    }

    private function inject(string $domain, string $inbox, array|string $body): array
    {
        if (strtolower(trim($domain)) === 'private' || trim($inbox) === '*') {
            throw new InvalidArgumentException('Injection requires an exact domain and inbox');
        }

        $result = $this->http->write('POST', ['domains', $domain, 'inboxes', $inbox], $body);
        if (($result['dropped'] ?? false) === true) {
            if (isset($result['id'])) {
                throw new ProtocolException('A dropped message cannot have a stored message ID');
            }
        } else {
            Json::requiredString($result, 'id');
        }

        return $result;
    }

    public function deleteInbox(string $domain, string $inbox): array
    {
        if (trim($inbox) === '*') {
            throw new InvalidArgumentException('Use deleteAllInboxes explicitly');
        }

        return $this->http->write('DELETE', ['domains', $domain, 'inboxes', $inbox]);
    }

    public function deleteAllInboxes(string $domain): array
    {
        return $this->http->write('DELETE', ['domains', $domain, 'inboxes']);
    }

    /** The callback receives one message at a time. Return false to close the connection. */
    public function streamMessages(string $domain, callable $onMessage, string $inbox = '*'): void
    {
        $path = ['domains', $domain, 'stream'];
        if ($inbox !== '*') {
            $path[] = $inbox;
        }

        $this->http->stream($path, $onMessage);
    }

    public function rules(string $domain): Rules
    {
        return new Rules($this->http, $domain);
    }

    /** A load test counts mail and discards its contents. Zero uses the plan default. */
    public function startLoadTest(string $domain, int $durationMinutes = 0): array
    {
        if ($durationMinutes < 0) {
            throw new InvalidArgumentException('Expected a nonnegative duration');
        }

        $result = $this->http->write('POST', ['domains', $domain, 'load-test', 'start'], [
            'duration_minutes' => $durationMinutes,
        ]);
        Json::requiredString($result, 'session_id');

        return $result;
    }

    public function loadTestStatus(string $domain): array
    {
        return $this->http->get(['domains', $domain, 'load-test', 'status']);
    }

    /** Bind a stop to the session that was started, even if another test is now active. */
    public function stopLoadTest(string $domain, string $sessionId): array
    {
        if (trim($sessionId) === '') {
            throw new InvalidArgumentException('Missing load test session ID');
        }

        return $this->http->write('POST', ['domains', $domain, 'load-test', 'stop'], query: [
            'session_id' => $sessionId,
        ]);
    }
}
