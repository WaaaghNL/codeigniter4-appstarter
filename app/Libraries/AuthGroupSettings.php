<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Exceptions\ConfigException;

/**
 * Reads the values of Config\AuthGroups with their correct types.
 *
 * It uses setting(), because Shield does that too. A site can thus store its own values in
 * the database. A value with an incorrect type stops the request: never guess about rights.
 */
final class AuthGroupSettings
{
    /**
     * @return list<string>
     */
    public function groupNames(): array
    {
        return array_map(strval(...), array_keys($this->read('groups')));
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return array_map(strval(...), array_keys($this->read('permissions')));
    }

    /**
     * The permissions that the matrix gives to a group. They can contain wildcards.
     *
     * @return list<string>
     */
    public function permissionsOfGroup(string $group): array
    {
        $granted = $this->read('matrix')[$group] ?? [];

        if (! is_array($granted)) {
            throw new ConfigException("AuthGroups.matrix: the value of \"{$group}\" must be an array.");
        }

        $permissions = [];

        foreach ($granted as $permission) {
            if (! is_string($permission)) {
                throw new ConfigException("AuthGroups.matrix: the permissions of \"{$group}\" must be strings.");
            }

            $permissions[] = $permission;
        }

        return $permissions;
    }

    public function defaultGroup(): string
    {
        $group = setting('AuthGroups.defaultGroup');

        return is_string($group) ? $group : throw new ConfigException('AuthGroups.defaultGroup must be a string.');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function read(string $name): array
    {
        $value = setting('AuthGroups.' . $name);

        return is_array($value) ? $value : throw new ConfigException("AuthGroups.{$name} must be an array.");
    }
}
