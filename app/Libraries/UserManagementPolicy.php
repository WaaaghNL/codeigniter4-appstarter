<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Exceptions\ForbiddenException;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use CodeIgniter\Shield\Entities\User;

/**
 * All rules that decide who may manage which user.
 *
 * The rights come from the permissions in Config\AuthGroups, so a project can
 * change them in the matrix. Only the superadmin rules are fixed.
 *
 * This class only answers questions. UserManager makes the changes.
 */
final class UserManagementPolicy
{
    public const SUPERADMIN     = 'superadmin';
    private const CREATE        = 'users.create';
    private const EDIT          = 'users.edit';
    private const DELETE        = 'users.delete';
    private const MANAGE_ADMINS = 'users.manage-admins';

    /**
     * These groups are always management groups, whatever the matrix says.
     */
    private const ADMIN_GROUPS = [self::SUPERADMIN, 'admin', 'developer'];

    /**
     * A group or user with one of these permissions can manage the site.
     */
    private const ADMIN_PERMISSION_PREFIXES = ['admin.', 'users.'];

    public function __construct(private readonly AuthGroupSettings $settings = new AuthGroupSettings())
    {
    }

    public function canList(?User $actor): bool
    {
        return $actor?->can(self::CREATE, self::EDIT, self::DELETE, self::MANAGE_ADMINS) ?? false;
    }

    public function canCreate(?User $actor): bool
    {
        return $actor?->can(self::CREATE) ?? false;
    }

    /**
     * May this user edit users at all? Use canEdit() for a specific user.
     */
    public function canEditUsers(?User $actor): bool
    {
        return $actor?->can(self::EDIT) ?? false;
    }

    /**
     * May this user delete users at all? Use canDelete() for a specific user.
     */
    public function canDeleteUsers(?User $actor): bool
    {
        return $actor?->can(self::DELETE) ?? false;
    }

    public function canEdit(User $actor, User $target): bool
    {
        return $this->canEditUsers($actor)
            && ($this->isSameUser($actor, $target) || $this->outranks($actor, $target));
    }

    public function canDelete(User $actor, User $target): bool
    {
        return $this->canDeleteUsers($actor)
            && ! $this->isSameUser($actor, $target)
            && $this->outranks($actor, $target);
    }

    public function canChangeGroups(User $actor, User $target): bool
    {
        return $this->canEditUsers($actor)
            && ! $this->isSameUser($actor, $target)
            && $this->outranks($actor, $target);
    }

    /**
     * May this user give this group to someone, or take it away?
     */
    public function canAssignGroup(User $actor, string $group): bool
    {
        return match (true) {
            $group === self::SUPERADMIN => $actor->inGroup(self::SUPERADMIN),
            $this->isAdminGroup($group) => $actor->can(self::MANAGE_ADMINS),
            default                     => true,
        };
    }

    /**
     * @return list<string>
     */
    public function assignableGroups(User $actor): array
    {
        return array_values(array_filter(
            $this->settings->groupNames(),
            fn (string $group): bool => $this->canAssignGroup($actor, $group),
        ));
    }

    /**
     * This method and the three below it return the logged-in user, who is never null then.
     *
     * @throws ForbiddenException
     */
    public function assertCanList(?User $actor): User
    {
        return $this->canList($actor) && $actor instanceof User ? $actor : throw $this->noRights();
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanCreate(?User $actor): User
    {
        return $this->canCreate($actor) && $actor instanceof User ? $actor : throw $this->noRights();
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanEditUsers(?User $actor): User
    {
        return $this->canEditUsers($actor) && $actor instanceof User ? $actor : throw $this->noRights();
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanDeleteUsers(?User $actor): User
    {
        return $this->canDeleteUsers($actor) && $actor instanceof User ? $actor : throw $this->noRights();
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanEdit(User $actor, User $target): void
    {
        $this->assert($this->canEdit($actor, $target));
    }

    /**
     * @param int $otherSuperadmins The number of superadmins without the target.
     *
     * @throws ForbiddenException
     */
    public function assertCanDelete(User $actor, User $target, int $otherSuperadmins): void
    {
        $this->assert($this->canDelete($actor, $target));

        if ($target->inGroup(self::SUPERADMIN)) {
            $this->assertSuperadminRemains($otherSuperadmins);
        }
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanChangeGroups(User $actor, User $target): void
    {
        $this->assert($this->canChangeGroups($actor, $target));
    }

    /**
     * @param list<string> $newGroups        All groups of the target after the change.
     * @param int          $otherSuperadmins The number of superadmins without the target.
     *
     * @throws ForbiddenException
     */
    public function assertCanSetGroups(User $actor, User $target, array $newGroups, int $otherSuperadmins): void
    {
        $this->assertCanChangeGroups($actor, $target);

        $oldGroups = array_values(array_filter($target->getGroups() ?? [], is_string(...)));
        $removed   = array_diff($oldGroups, $newGroups);

        foreach ([...$removed, ...array_diff($newGroups, $oldGroups)] as $group) {
            $this->assertCanAssignGroup($actor, $group);
        }

        if (in_array(self::SUPERADMIN, $removed, true)) {
            $this->assertSuperadminRemains($otherSuperadmins);
        }
    }

    /**
     * @throws ForbiddenException
     */
    public function assertCanAssignGroup(User $actor, string $group): void
    {
        $this->assert($this->canAssignGroup($actor, $group));
    }

    /**
     * May the actor manage this account, given the rights of the account itself?
     */
    private function outranks(User $actor, User $target): bool
    {
        return match (true) {
            $target->inGroup(self::SUPERADMIN) => $actor->inGroup(self::SUPERADMIN),
            $this->isAdminAccount($target)     => $actor->can(self::MANAGE_ADMINS),
            default                            => true,
        };
    }

    private function isAdminAccount(User $user): bool
    {
        // can() also finds permissions that the user has without a group.
        return $user->inGroup(...self::ADMIN_GROUPS) || $user->can(...$this->adminPermissions());
    }

    private function isAdminGroup(string $group): bool
    {
        if (in_array($group, self::ADMIN_GROUPS, true)) {
            return true;
        }

        $granted = $this->settings->permissionsOfGroup($group);

        foreach ($this->adminPermissions() as $permission) {
            if (PermissionMatcher::matches($permission, $granted)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function adminPermissions(): array
    {
        $isAdminPermission = static function (string $permission): bool {
            foreach (self::ADMIN_PERMISSION_PREFIXES as $prefix) {
                if (str_starts_with($permission, $prefix)) {
                    return true;
                }
            }

            return false;
        };

        return array_values(array_filter($this->settings->permissionNames(), $isAdminPermission));
    }

    private function isSameUser(User $actor, User $target): bool
    {
        return (int) $actor->id === (int) $target->id;
    }

    private function assertSuperadminRemains(int $otherSuperadmins): void
    {
        if ($otherSuperadmins < 1) {
            throw new ForbiddenException('Er moet altijd een superadmin overblijven.');
        }
    }

    private function assert(bool $allowed): void
    {
        if (! $allowed) {
            throw $this->noRights();
        }
    }

    private function noRights(): ForbiddenException
    {
        return new ForbiddenException('U hebt geen rechten voor deze actie.');
    }
}
