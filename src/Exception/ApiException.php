<?php

declare(strict_types=1);

namespace MailTd\Exception;

use RuntimeException;

/** An HTTP rejection or a terminal event on an established SSE subscription. */
final class ApiException extends RuntimeException
{
    public readonly string $errorCode;
    public readonly ?string $requestId;
    public readonly mixed $details;

    /** @internal */
    public function __construct(
        public readonly int $status,
        array $payload,
        ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        ?string $event = null,
    ) {
        $code = $payload['error'] ?? $payload['code'] ?? null;
        $this->errorCode = is_string($code) ? $code : ($event ?? "http_$status");
        $this->requestId = is_string($payload['request_id'] ?? null) ? $payload['request_id'] : $requestId;
        $this->details = $event !== null ? $payload : ($payload['details'] ?? null);

        $message = $payload['message'] ?? null;
        parent::__construct(is_string($message) ? $message : "Mail.td HTTP $status ($this->errorCode)", $status);
    }
}
