<?php

declare(strict_types=1);

namespace MailTd\Internal;

use Closure;
use CurlHandle;
use MailTd\Exception\ApiException;
use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;

/** @internal One bounded SSE frame, independent of HTTP chunk boundaries. */
final class InboxStream
{
    private const MAX_FRAME = 65_536;

    private readonly Closure $onMessage;
    private string $frame = '';
    private int $lineStart = 0;
    private bool $stopped = false;
    private string $errorBody = '';

    public function __construct(callable $onMessage)
    {
        $this->onMessage = $onMessage(...);
    }

    public function stopped(): bool
    {
        return $this->stopped;
    }

    public function errorBody(): string
    {
        return $this->errorBody;
    }

    public function options(float $timeout): array
    {
        $lastActivity = hrtime(true);

        return [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function () use (&$lastActivity, $timeout): int {
                if (hrtime(true) - $lastActivity >= $timeout * 1_000_000_000) {
                    throw new TransportException('Event stream timed out', CURLE_OPERATION_TIMEDOUT);
                }

                return 0;
            },
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $chunk) use (&$lastActivity): int {
                $lastActivity = hrtime(true);
                $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if ($status < 200 || $status >= 300) {
                    $this->errorBody .= substr($chunk, 0, self::MAX_FRAME - strlen($this->errorBody));

                    return strlen($chunk);
                }

                $mime = explode(';', (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE), 2)[0];
                if (strtolower(trim($mime)) !== 'text/event-stream') {
                    throw new ProtocolException('Expected text/event-stream');
                }

                $this->feed($chunk);

                return $this->stopped ? 0 : strlen($chunk);
            },
        ];
    }

    public function feed(string $chunk): void
    {
        $offset = 0;
        $size = strlen($chunk);
        while ($offset < $size && !$this->stopped) {
            $end = strpos($chunk, "\n", $offset);
            $length = ($end === false ? $size : $end + 1) - $offset;
            if (strlen($this->frame) + $length > self::MAX_FRAME) {
                throw new ProtocolException('SSE frame exceeds 64 KiB');
            }

            $this->frame .= substr($chunk, $offset, $length);
            if ($end === false) {
                return;
            }

            $offset = $end + 1;
            $lineLength = strlen($this->frame) - $this->lineStart;
            if ($lineLength === 1 || ($lineLength === 2 && str_ends_with($this->frame, "\r\n"))) {
                $this->dispatch();
                $this->frame = '';
            }
            $this->lineStart = strlen($this->frame);
        }
    }

    private function dispatch(): void
    {
        $event = 'message';
        $data = [];
        foreach (explode("\n", $this->frame) as $line) {
            $parts = explode(':', rtrim($line, "\r"), 2);
            $value = $parts[1] ?? '';
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            if ($parts[0] === 'event') {
                $event = $value;
            } elseif ($parts[0] === 'data') {
                $data[] = $value;
            }
        }

        if ($data === []) {
            return;
        }
        if (in_array($event, ['error', 'quota_exceeded', 'reconnect'], true)) {
            throw new ApiException(200, Json::object(implode("\n", $data)), event: $event);
        }
        if ($event === 'message' || $event === '') {
            $message = Json::object(implode("\n", $data));
            Json::requiredString($message, 'id');
            $this->stopped = ($this->onMessage)($message) === false;
        }
    }
}
