<?php

declare(strict_types=1);

namespace MailTd;

use MailTd\Internal\Transport;

/** Routing rules for one private domain. */
final readonly class Rules
{
    /** @internal */
    public function __construct(private Transport $http, private string $domain)
    {
    }

    public function list(): array
    {
        return $this->http->get(['domains', $this->domain, 'rules']);
    }

    public function get(string $id): array
    {
        return $this->http->get(['domains', $this->domain, 'rules', $id]);
    }

    public function create(array $rule): array
    {
        return $this->http->write('POST', ['domains', $this->domain, 'rules'], $rule);
    }

    public function update(string $id, array $changes): array
    {
        return $this->http->write('PUT', ['domains', $this->domain, 'rules', $id], $changes);
    }

    public function delete(string $id): void
    {
        $this->http->noContent('DELETE', ['domains', $this->domain, 'rules', $id]);
    }

    public function enable(string $id): array
    {
        return $this->http->write('POST', ['domains', $this->domain, 'rules', $id, 'enable']);
    }

    public function disable(string $id): array
    {
        return $this->http->write('POST', ['domains', $this->domain, 'rules', $id, 'disable']);
    }

    public function deliveries(string $id): array
    {
        return $this->http->get(['domains', $this->domain, 'rules', $id, 'deliveries']);
    }
}
