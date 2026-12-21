<?php

declare(strict_types=1);

namespace MailTd;

use MailTd\Internal\Auth;
use MailTd\Internal\Transport;
use SensitiveParameter;

/** Opening a mailbox never changes the client's credentials. */
final readonly class Client
{
    public const VERSION = '3.1.1';
    private const BASE_URL = 'https://api.mail.td/api/v2';

    public Mailboxes $mailboxes;
    public CatchAll $catchAll;
    public Webhooks $webhooks;
    public Tokens $tokens;
    public Workspace $workspace;

    public function __construct(
        #[SensitiveParameter] string|Auth $token,
        string $baseUrl = self::BASE_URL,
        float $timeout = 30.0,
        int $maxRetries = 3,
    ) {
        $http = new Transport($token, $baseUrl, $timeout, $maxRetries);
        $this->mailboxes = new Mailboxes($http);
        $this->catchAll = new CatchAll($http);
        $this->webhooks = new Webhooks($http);
        $this->tokens = new Tokens($http);
        $this->workspace = new Workspace($http);
    }

    public static function guest(string $baseUrl = self::BASE_URL, float $timeout = 30.0): self
    {
        return new self(Auth::Guest, $baseUrl, $timeout);
    }

    /** @return array{id: string, address: string, token: string, password: string} */
    public function quick(): array
    {
        return $this->mailboxes->quick();
    }
}
