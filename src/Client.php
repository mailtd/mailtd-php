<?php

declare(strict_types=1);

namespace MailTd;

use MailTd\Internal\Transport;
use SensitiveParameter;

/** Each client has one credential. Opening a mailbox never changes that credential. */
final readonly class Client
{
    public const VERSION = '3.0.0';

    public Mailboxes $mailboxes;
    public CatchAll $catchAll;
    public Webhooks $webhooks;
    public Tokens $tokens;
    public Workspace $workspace;

    public function __construct(
        #[SensitiveParameter] string $token,
        string $baseUrl = 'https://api.mail.td/api/v2',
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
}
