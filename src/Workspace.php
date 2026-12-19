<?php

declare(strict_types=1);

namespace MailTd;

use InvalidArgumentException;
use MailTd\Internal\Transport;

/** Team membership, plan and usage for the current workspace. */
final readonly class Workspace
{
    /** @internal */
    public function __construct(private Transport $http)
    {
    }

    public function listTeams(): array
    {
        return $this->http->get(['teams']);
    }

    public function listMembers(): array
    {
        return $this->http->get(['team', 'members']);
    }

    public function inviteMember(string $email, string $role): array
    {
        return $this->http->write('POST', ['team', 'members'], [
            'email' => $email,
            'role' => self::assignableRole($role),
        ]);
    }

    public function updateMemberRole(string $id, string $role): array
    {
        return $this->http->write('PATCH', ['team', 'members', $id], [
            'role' => self::assignableRole($role),
        ]);
    }

    public function removeMember(string $id): void
    {
        $this->http->noContent('DELETE', ['team', 'members', $id]);
    }

    public function plan(): array
    {
        return $this->http->get(['billing', 'plan']);
    }

    public function stats(int $days = 30): array
    {
        return $this->http->get(['team', 'stats'], ['days' => $days]);
    }

    private static function assignableRole(string $role): string
    {
        if (!in_array($role, ['admin', 'member', 'viewer'], true)) {
            throw new InvalidArgumentException('Expected admin, member or viewer role');
        }

        return $role;
    }
}
