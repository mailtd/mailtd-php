<?php

declare(strict_types=1);

namespace MailTd;

use InvalidArgumentException;
use MailTd\Internal\Transport;

/** A reference to one private message. Constructing it performs no I/O. */
final readonly class PrivateMessage
{
    /** @internal */
    public function __construct(private Transport $http, private array $path)
    {
    }

    public function get(): array
    {
        return $this->http->get($this->path);
    }

    /** This read can delete mail. The SDK never retries it. */
    public function readAndDelete(string $delay = '0s'): array
    {
        if (trim($delay) === '') {
            throw new InvalidArgumentException('Missing deletion delay');
        }

        return $this->http->get($this->path, ['delete' => $delay]);
    }

    public function headers(): array
    {
        return $this->http->get([...$this->path, 'headers']);
    }

    public function links(): array
    {
        return $this->http->get([...$this->path, 'links']);
    }

    public function linksFull(): array
    {
        return $this->http->get([...$this->path, 'linksfull']);
    }

    public function smtpLog(): array
    {
        return $this->http->get([...$this->path, 'smtplog']);
    }

    public function text(): string
    {
        return $this->http->download([...$this->path, 'text'], 'text/plain');
    }

    public function textPlain(): string
    {
        return $this->http->download([...$this->path, 'textplain'], 'text/plain');
    }

    public function textHtml(): string
    {
        return $this->http->download([...$this->path, 'texthtml'], 'text/html');
    }

    public function raw(): string
    {
        return $this->http->download([...$this->path, 'raw'], 'message/rfc822');
    }

    public function attachments(): array
    {
        return $this->http->get([...$this->path, 'attachments']);
    }

    public function downloadAttachment(string $id): string
    {
        return $this->http->download([...$this->path, 'attachments', $id]);
    }

    public function delete(): array
    {
        return $this->http->write('DELETE', $this->path);
    }
}
