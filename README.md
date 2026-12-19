<p align="center">
  <a href="https://mail.td">
    <img src="https://mail.td/logo-readme.svg" width="180" alt="Mail.td">
  </a>
</p>

<p align="center">
  <a href="https://packagist.org/packages/mailtd/mailtd"><img src="https://img.shields.io/packagist/v/mailtd/mailtd" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/mailtd/mailtd"><img src="https://img.shields.io/packagist/dt/mailtd/mailtd" alt="Packagist Downloads"></a>
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4" alt="PHP 8.2+">
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-4C9A2A" alt="MIT License"></a>
</p>

# Mail.td PHP SDK

Give each integration test its own private inbox or receive mail in a password-protected mailbox.
Version 3 uses PHP's cURL extension to access the [Mail.td HTTP API v2](https://mail.td/api/v2/docs).

[Installation](#installation) · [Quick mailbox](#quick-mailbox) · [Private inboxes](#private-inboxes) · [Personal mailboxes](#personal-mailboxes) · [Live messages](#live-messages) · [Errors](#errors-and-retries)

## Installation

You need PHP 8.2 or later, the cURL extension and Composer. Install the package in your project:

```bash
composer require mailtd/mailtd
```

You can create a [quick mailbox](#quick-mailbox) as a guest. For the authenticated examples,
create an [API token](https://mail.td/pro/tokens) with `personal_full` access in your personal workspace.
The examples use the live API by default. In Bash, enter the token without saving it in shell history.

```bash
read -r -s -p "Mail.td API token: " MAILTD_TOKEN
echo
export MAILTD_TOKEN
```

Save one example as `example.php` next to your application's `composer.json` and run `php example.php`.
JSON objects become associative arrays with the original field names.

## Quick mailbox

The generated password is six characters long and includes uppercase letters, lowercase letters and digits.

`quick()` generates a random address and password on the default system domain, or the first
available system domain if there is no default. Guests solve proof of work locally.
The call is synchronous. In an event-driven application, run it in a worker.

```php
<?php

declare(strict_types=1);

use MailTd\Client;

require __DIR__ . '/vendor/autoload.php';

$mailbox = Client::guest()->quick();
$reader = new Client($mailbox['token']);
$page = $reader->mailboxes->listMessages($mailbox['id']);
echo $mailbox['address'], PHP_EOL;
```

To create the mailbox with your API token, replace the guest creation line with the following code.
The SDK sends your token on both requests and skips proof of work. Authentication failures stop the call.

```php
$token = getenv('MAILTD_TOKEN') ?: throw new RuntimeException('Set MAILTD_TOKEN');
$mailbox = (new Client($token))->quick();
```

The result contains `id`, `address`, `token` and `password`. Keep the mailbox token and password
out of logs. The original client keeps its credentials. To use a local test server, pass
`baseUrl: 'http://127.0.0.1:8080'` to both `Client::guest()` and `new Client(...)`.

## Private inboxes

Mail.td is receive-only. HTTP injection delivers a test message directly to your private inbox.
The example uses a unique address, checks for a routing rule that dropped the message
and verifies the stored subject by message ID. A workspace token with write access also works here.

```php
<?php

declare(strict_types=1);

use MailTd\Client;

require __DIR__ . '/vendor/autoload.php';

$token = getenv('MAILTD_TOKEN') ?: throw new RuntimeException('Set MAILTD_TOKEN');
$client = new Client($token);
$testing = $client->catchAll;
$hosted = $testing->activeHostedDomain() ?? throw new RuntimeException('No active hosted domain');
$domain = $hosted['domain'];
$inbox = 'invoice-' . bin2hex(random_bytes(6));

$receipt = $testing->injectEmail(
    domain: $domain,
    inbox: $inbox,
    from: 'billing@example.com',
    subject: 'Monthly invoice #1042',
    text: 'Your invoice is ready.',
);
if ($receipt['dropped'] ?? false) {
    throw new RuntimeException('A routing rule dropped the message');
}

$mail = $testing->message($domain, $receipt['id'])->get();
if ($mail['subject'] !== 'Monthly invoice #1042') {
    throw new RuntimeException('Unexpected invoice subject');
}
echo $mail['subject'], PHP_EOL;
```

On success, the program prints `Monthly invoice #1042`.

To test SMTP delivery, send a message from your application to `"$inbox@$domain"` instead.
Call `$testing->waitForEmail($domain, $inbox, 30)` for one server-side wait. Existing messages
can return immediately. An empty result is `null`.

## Personal mailboxes

Choose a new password for this mailbox. Keep it separate from your API token.

```bash
read -r -s -p "New mailbox password: " MAILTD_MAILBOX_PASSWORD
echo
export MAILTD_MAILBOX_PASSWORD
```

Each run creates a mailbox that remains available after the program exits.
Send an email with the subject `Hello Mail.td` to the printed address within 60 seconds.
The program prints the subject of the first message it receives.

```php
<?php

declare(strict_types=1);

use MailTd\Client;

require __DIR__ . '/vendor/autoload.php';

$token = getenv('MAILTD_TOKEN') ?: throw new RuntimeException('Set MAILTD_TOKEN');
$password = getenv('MAILTD_MAILBOX_PASSWORD') ?: throw new RuntimeException('Set MAILTD_MAILBOX_PASSWORD');
$client = new Client($token);
$boxes = $client->mailboxes;
$domain = $boxes->listAvailableDomains()[0]['domain'] ?? throw new RuntimeException('No available domain');
$address = 'qa-' . bin2hex(random_bytes(6)) . '@' . $domain;
$account = $boxes->create($address, $password);
echo 'Send a test message to ', $account['address'], PHP_EOL;

$first = $boxes->waitForEmail($account['id'], timeout: 60);
if ($first === null) {
    echo 'No message arrived. Check the mailbox later.', PHP_EOL;
    return;
}

$mail = $boxes->getMessage($account['id'], $first['id']);
echo $mail['subject'] ?? '(no subject)', PHP_EOL;
```

`listAvailableDomains()` includes eligible system domains and your own verified custom domains.
Personal waits poll page one every two seconds.

To reopen a mailbox, call `$boxes->exchangeToken($address, $password)` with its address and password.
For a mailbox in your personal history, use `$boxes->switchHistoryMailbox($account['id'])`.
Both return a mailbox token and leave the current client unchanged. Use a separate client
for the mailbox token and keep it out of logs.

## Live messages

Use a CLI process or a queue worker for long-lived subscriptions. This example listens to the
`qa` inbox across active private domains. Replace `'private'` with one domain to narrow the stream.

```php
<?php

declare(strict_types=1);

use MailTd\Client;

require __DIR__ . '/vendor/autoload.php';

$token = getenv('MAILTD_TOKEN') ?: throw new RuntimeException('Set MAILTD_TOKEN');
$client = new Client($token);
$client->catchAll->streamMessages(
    domain: 'private',
    onMessage: static function (array $message): bool {
        echo 'Received ', $message['id'], PHP_EOL;

        return false;
    },
    inbox: 'qa',
);
```

The callback runs synchronously. Return `false` to close the subscription, or `true` to keep listening.
Omit `inbox` to listen across all inboxes. A server drain raises `ApiException` with code `reconnect`
and a `retry_ms` hint in `details`. Reconnect explicitly, check for missed messages and deduplicate by ID.

## API guide

| Entry point | Operations |
| --- | --- |
| `$client->quick()` | Create a random password-protected mailbox |
| `$client->mailboxes` | Personal mailboxes, history, messages, attachments and custom domains |
| `$client->catchAll` | Private domains, inboxes, injection, long polling, SSE and SMTP load tests |
| `$client->catchAll->message($domain, $id)` | Headers, links, text, HTML, SMTP logs, attachments and original bytes |
| `$client->catchAll->rules($domain)` | Routing rules and delivery logs |
| `$client->webhooks` | Outbound subscriptions, inbound endpoints and secret rotation |
| `$client->workspace` | Members, roles, usage and plan information |
| `$client->tokens` | Personal and scoped API tokens |

- Call `listMessages($domain, $inbox, limit: 25)` on `$client->catchAll`. Pass `next_cursor`
  as `cursor:` on the next call until it is absent or empty. Use either `cursor` or `skip`.
  Setting `deleteAfter` schedules deletion of the returned messages.
- `getSource()`, `raw()` and `downloadAttachment()` return binary strings. Write them directly
  to a file without character conversion.
- Webhook updates preserve omitted fields. Passing `['domain_id' => null]` clears the binding.
- SMTP load tests count messages and discard their contents. Use `recipient_prefix` or
  `header_token` only for test traffic. Keep the original `session_id` for `stopLoadTest`.

## Errors and retries

- `MailTd\Exception\ApiException` exposes `status`, `errorCode`, `requestId`, `details`
  and `retryAfter` in seconds. Terminal SSE events can have HTTP status 200.
- `MailTd\Exception\TransportException` reports connection failures, timeouts and an unexpected
  end of the stream. `MailTd\Exception\ProtocolException` reports malformed responses.
- `quick()` propagates HTTP and network errors immediately. Only a valid guest proof challenge
  triggers another submission, up to three times, with at least one second between attempts.
- Other read-only GET requests retry up to three times on HTTP 429 and 503. The SDK respects
  `Retry-After` and `RateLimit-Reset`. It returns the error immediately for delays above 30 seconds.
  Without a hint, delays start at 500 ms and double. Writes, reads with deletion, personal mailbox
  polling and SSE subscriptions are never automatically replayed.
- Configure the client with `new Client($token, timeout: 30, maxRetries: 0)` to disable retries.
  The timeout applies to each HTTP attempt and to idle time on an SSE connection.
  A private long poll allows at least the requested wait plus 10 seconds.

### Troubleshooting

| Symptom | What to check |
| --- | --- |
| HTTP 400 on mailbox creation | Use 1–20 characters before `@`. Use lowercase ASCII letters, digits, dots, underscores or hyphens. Start and end with a letter or digit. |
| HTTP 401 or 403 | Check which token the client uses. A scoped workspace token only covers its workspace. |
| HTTP 429 on creation | Space creation attempts at least one second apart, including failed attempts. Respect the server's retry delay. |
| No message arrived | Check the recipient address and read the same mailbox again. Running the entire example creates a different address. |

## Development

From the SDK directory, run `composer install` and `composer test`.
Tests start a temporary PHP subprocess on the loopback interface. They require no Mail.td credentials.

## License

[MIT](LICENSE)
