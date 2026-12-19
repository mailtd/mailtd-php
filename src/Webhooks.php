<?php

declare(strict_types=1);

namespace MailTd;

use MailTd\Internal\Transport;
use SensitiveParameter;

/** Outbound subscriptions and inbound HTTP endpoints. */
final readonly class Webhooks
{
    /** @internal */
    public function __construct(private Transport $http)
    {
    }

    public function list(): array
    {
        return $this->http->get(['webhooks']);
    }

    public function get(string $id): array
    {
        return $this->http->get(['webhooks', $id]);
    }

    public function create(array $webhook): array
    {
        return $this->http->write('POST', ['webhooks'], $webhook);
    }

    /** Omit domain_id to retain the binding. Set it to null to clear it. */
    public function update(string $id, array $changes): array
    {
        return $this->http->write('PUT', ['webhooks', $id], $changes);
    }

    public function delete(string $id): void
    {
        $this->http->noContent('DELETE', ['webhooks', $id]);
    }

    public function rotateSecret(string $id): array
    {
        return $this->http->write('POST', ['webhooks', $id, 'rotate']);
    }

    public function enable(string $id): array
    {
        return $this->http->write('POST', ['webhooks', $id, 'enable']);
    }

    public function disable(string $id): array
    {
        return $this->http->write('POST', ['webhooks', $id, 'disable']);
    }

    public function test(string $id): array
    {
        return $this->http->write('POST', ['webhooks', $id, 'test']);
    }

    public function deliveries(string $id): array
    {
        return $this->http->get(['webhooks', $id, 'deliveries']);
    }

    public function listInbound(): array
    {
        return $this->http->get(['inbound-endpoints']);
    }

    public function getInbound(string $id): array
    {
        return $this->http->get(['inbound-endpoints', $id]);
    }

    public function createInbound(#[SensitiveParameter] array $endpoint): array
    {
        return $this->http->write('POST', ['inbound-endpoints'], $endpoint);
    }

    public function deleteInbound(string $id): void
    {
        $this->http->noContent('DELETE', ['inbound-endpoints', $id]);
    }

    /** Omit the secret to have Mail.td generate one. */
    public function rotateInboundSecret(string $id, #[SensitiveParameter] ?string $secret = null): array
    {
        $body = $secret === null ? null : ['signing_secret' => $secret];

        return $this->http->write('POST', ['inbound-endpoints', $id, 'rotate'], $body);
    }
}
