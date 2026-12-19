<?php

declare(strict_types=1);

namespace MailTd;

use InvalidArgumentException;
use MailTd\Internal\Transport;

/** Save newly issued tokens immediately. Later reads return metadata only. */
final readonly class Tokens
{
    /** @internal */
    public function __construct(private Transport $http)
    {
    }

    public function list(): array
    {
        return $this->http->get(['tokens']);
    }

    public function get(string $id): array
    {
        return $this->http->get(['tokens', $id]);
    }

    public function createPersonal(string $name): array
    {
        return $this->http->write('POST', ['tokens'], ['name' => $name, 'access_mode' => 'personal_full']);
    }

    public function createScoped(string $name, string $scope): array
    {
        if (!in_array($scope, ['read', 'write', 'admin'], true)) {
            throw new InvalidArgumentException('Expected read, write or admin scope');
        }

        return $this->http->write('POST', ['tokens'], [
            'name' => $name,
            'access_mode' => 'catchall_scoped',
            'scope' => $scope,
        ]);
    }

    public function revoke(string $id): void
    {
        $this->http->noContent('DELETE', ['tokens', $id]);
    }
}
