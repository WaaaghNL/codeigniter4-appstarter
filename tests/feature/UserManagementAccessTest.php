<?php

declare(strict_types=1);

use CodeIgniter\Shield\Entities\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UserManagementTestCase;

/**
 * Who may do what. All changes are direct POST requests.
 *
 * @internal
 */
final class UserManagementAccessTest extends UserManagementTestCase
{
    private const NEW_DETAILS = [
        'username' => 'changed',
        'email'    => 'changed@example.test',
        'password' => 'Another-Strong-Secret-77',
    ];

    private function actor(string $role): ?User
    {
        return $role === 'visitor' ? null : $this->makeUser('actor', $role);
    }

    /**
     * @param array<string, list<string>> $allowed
     *
     * @return iterable<string, array{string, string, bool}>
     */
    private static function matrix(array $allowed): iterable
    {
        foreach ($allowed as $actor => $targets) {
            foreach (['superadmin', 'admin', 'developer', 'user'] as $target) {
                yield "{$actor} -> {$target}" => [$actor, $target, in_array($target, $targets, true)];
            }
        }
    }

    #[DataProvider('provideUpdate')]
    public function testUpdate(string $actorRole, string $targetRole, bool $allowed): void
    {
        $actor  = $this->actor($actorRole);
        $target = $this->makeUser('target', $targetRole);
        $path   = 'shield/update/' . $target->id;

        $form = $this->send('GET', 'shield/edit/' . $target->id, $actor);
        $this->assertSame($allowed ? 200 : 403, $form['status']);

        if (! $allowed) {
            $this->assertPostStatus(403, $path, $actor, self::NEW_DETAILS);
            $this->assertAccountUnchanged($target);

            return;
        }

        $this->assertPostAccepted($path, $actor, self::NEW_DETAILS);

        $stored = $this->reload($target);
        $this->assertSame('changed', $stored->username);
        $this->assertSame('changed@example.test', $stored->email);
        $this->assertTrue(password_verify(self::NEW_DETAILS['password'], $stored->password_hash));
        $this->assertGroups([$targetRole], $target);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideUpdate(): iterable
    {
        yield from self::matrix([
            'superadmin' => ['superadmin', 'admin', 'developer', 'user'],
            'admin'      => ['user'],
            'developer'  => ['user'],
            'user'       => [],
            'visitor'    => [],
        ]);
    }

    #[DataProvider('provideDelete')]
    public function testDelete(string $actorRole, string $targetRole, bool $allowed): void
    {
        $actor  = $this->actor($actorRole);
        $target = $this->makeUser('target', $targetRole);
        $path   = 'shield/delete/' . $target->id;

        if (! $allowed) {
            $this->assertPostStatus(403, $path, $actor);
            $this->assertAccountUnchanged($target);

            return;
        }

        $this->assertPostAccepted($path, $actor);
        $this->assertNull($this->reload($target));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideDelete(): iterable
    {
        yield from self::matrix([
            'superadmin' => ['superadmin', 'admin', 'developer', 'user'],
            'admin'      => ['user'],
            'developer'  => [],
            'user'       => [],
            'visitor'    => [],
        ]);
    }

    #[DataProvider('provideCreateAndList')]
    public function testCreateAndList(string $actorRole, bool $allowed): void
    {
        $actor = $this->actor($actorRole);

        $this->assertSame($allowed ? 200 : 403, $this->send('GET', 'shield', $actor)['status']);
        $this->assertSame($allowed ? 200 : 403, $this->send('GET', 'shield/create', $actor)['status']);

        if (! $allowed) {
            $this->assertPostStatus(403, 'shield/store', $actor, self::NEW_DETAILS);
            $this->assertNull($this->users()->findByCredentials(['email' => 'changed@example.test']));

            return;
        }

        // Extra fields in the request must have no effect.
        $this->assertPostAccepted('shield/store', $actor, self::NEW_DETAILS + ['groups' => ['superadmin']]);

        $created = $this->users()->findByCredentials(['email' => 'changed@example.test']);
        $this->assertNotNull($created);
        $this->assertGroups(['user'], $created);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideCreateAndList(): iterable
    {
        yield 'superadmin' => ['superadmin', true];

        yield 'admin' => ['admin', true];

        yield 'developer' => ['developer', true];

        yield 'user' => ['user', false];

        yield 'visitor' => ['visitor', false];
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    #[DataProvider('provideChangeGroups')]
    public function testChangeGroups(string $actorRole, array $before, array $after, bool $allowed): void
    {
        $actor  = $this->actor($actorRole);
        $target = $this->makeUser('target', ...$before);
        $path   = 'shield/permissions/' . $target->id;

        if ($allowed) {
            $this->assertPostAccepted($path, $actor, ['groups' => $after]);
            $this->assertGroups($after, $target);

            return;
        }

        $this->assertPostStatus(403, $path, $actor, ['groups' => $after]);
        $this->assertGroups($before, $target);
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, bool}>
     */
    public static function provideChangeGroups(): iterable
    {
        foreach (['superadmin', 'admin', 'developer'] as $group) {
            yield "superadmin gives {$group}" => ['superadmin', ['user'], ['user', $group], true];

            yield "superadmin takes {$group}" => ['superadmin', ['user', $group], ['user'], true];

            foreach (['admin', 'developer', 'user', 'visitor'] as $actor) {
                yield "{$actor} gives {$group}" => [$actor, ['user'], ['user', $group], false];

                yield "{$actor} takes {$group}" => [$actor, ['user', $group], ['user'], false];
            }
        }

        yield 'admin gives beta' => ['admin', ['user'], ['user', 'beta'], true];

        yield 'developer takes beta' => ['developer', ['user', 'beta'], ['user'], true];

        yield 'user gives beta' => ['user', ['user'], ['user', 'beta'], false];

        yield 'visitor gives beta' => ['visitor', ['user'], ['user', 'beta'], false];
    }

    public function testRefusedGroupChangeSavesNothing(): void
    {
        $actor  = $this->makeUser('actor', 'admin');
        $target = $this->makeUser('target', 'user');

        // "beta" is allowed for this actor, "admin" is not.
        $this->assertPostStatus(403, 'shield/permissions/' . $target->id, $actor, ['groups' => ['beta', 'admin']]);
        $this->assertGroups(['user'], $target);
    }

    #[DataProvider('provideRoles')]
    public function testNobodyChangesOwnGroups(string $role): void
    {
        $this->makeUser('other', 'superadmin');
        $actor = $this->makeUser('actor', $role);
        $path  = 'shield/permissions/' . $actor->id;

        $this->assertSame(403, $this->send('GET', $path, $actor)['status']);
        $this->assertPostStatus(403, $path, $actor, ['groups' => ['superadmin']]);
        $this->assertPostStatus(403, $path, $actor, ['groups' => ['user', 'beta']]);
        $this->assertPostStatus(403, $path, $actor);
        $this->assertGroups([$role], $actor);
    }

    #[DataProvider('provideRoles')]
    public function testNobodyDeletesOwnAccount(string $role): void
    {
        $this->makeUser('other', 'superadmin');
        $actor = $this->makeUser('actor', $role);

        $this->assertPostStatus(403, 'shield/delete/' . $actor->id, $actor);
        $this->assertAccountUnchanged($actor);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRoles(): iterable
    {
        yield 'superadmin' => ['superadmin'];

        yield 'admin' => ['admin'];

        yield 'developer' => ['developer'];

        yield 'user' => ['user'];
    }

    public function testAdminEditsOwnDetails(): void
    {
        $actor = $this->makeUser('actor', 'admin');

        $this->assertPostAccepted('shield/update/' . $actor->id, $actor, self::NEW_DETAILS);
        $this->assertSame('changed@example.test', $this->reload($actor)->email);
    }

    public function testMatrixGivesAdminsTheRightToManageAdmins(): void
    {
        config('AuthGroups')->matrix['admin'][] = 'users.manage-admins';

        $actor  = $this->makeUser('actor', 'admin');
        $admin  = $this->makeUser('target', 'admin');
        $super  = $this->makeUser('boss', 'superadmin');
        $groups = 'shield/permissions/';

        $this->assertPostAccepted('shield/update/' . $admin->id, $actor, self::NEW_DETAILS);
        $this->assertPostAccepted($groups . $admin->id, $actor, ['groups' => ['developer']]);
        $this->assertGroups(['developer'], $admin);

        // The superadmin rules do not depend on the matrix.
        $this->assertPostStatus(403, $groups . $admin->id, $actor, ['groups' => ['superadmin']]);
        $this->assertPostStatus(403, $groups . $super->id, $actor, ['groups' => ['user']]);
        $this->assertPostStatus(403, 'shield/update/' . $super->id, $actor, self::NEW_DETAILS);
        $this->assertPostStatus(403, 'shield/delete/' . $super->id, $actor);
        $this->assertGroups(['developer'], $admin);
        $this->assertAccountUnchanged($super);
        $this->assertPostAccepted('shield/delete/' . $admin->id, $actor);
    }

    public function testMatrixCanTakeAwayARight(): void
    {
        config('AuthGroups')->matrix['admin'] = ['admin.access', 'users.edit'];

        $actor  = $this->makeUser('actor', 'admin');
        $target = $this->makeUser('target', 'user');

        $this->assertPostStatus(403, 'shield/delete/' . $target->id, $actor);
        $this->assertPostStatus(403, 'shield/store', $actor, self::NEW_DETAILS);
        $this->assertAccountUnchanged($target);
    }

    public function testProjectGroupWithManagementRightsIsProtected(): void
    {
        config('AuthGroups')->groups['manager'] = ['title' => 'Manager', 'description' => ''];
        config('AuthGroups')->matrix['manager'] = ['users.*'];

        $actor   = $this->makeUser('actor', 'admin');
        $target  = $this->makeUser('target', 'user');
        $manager = $this->makeUser('manager', 'manager');

        $this->assertPostStatus(403, 'shield/permissions/' . $target->id, $actor, ['groups' => ['manager']]);
        $this->assertPostStatus(403, 'shield/update/' . $manager->id, $actor, self::NEW_DETAILS);
        $this->assertGroups(['user'], $target);
        $this->assertAccountUnchanged($manager);
    }

    public function testAccountWithDirectManagementPermissionIsProtected(): void
    {
        $actor  = $this->makeUser('actor', 'admin');
        $target = $this->makeUser('target', 'user')->addPermission('users.manage-admins');

        $this->assertPostStatus(403, 'shield/update/' . $target->id, $actor, self::NEW_DETAILS);
        $this->assertAccountUnchanged($target);
    }

    public function testListShowsOnlyAllowedActions(): void
    {
        $actor  = $this->makeUser('actor', 'admin');
        $target = $this->makeUser('target', 'user');
        $super  = $this->makeUser('boss', 'superadmin');

        $body = (string) $this->send('GET', 'shield', $actor)['response']->response()->getBody();

        foreach (['edit', 'permissions', 'delete'] as $action) {
            $this->assertStringContainsString("shield/{$action}/{$target->id}\"", $body);
            $this->assertStringNotContainsString("shield/{$action}/{$super->id}\"", $body);
        }

        $this->assertStringContainsString("shield/edit/{$actor->id}\"", $body);
        $this->assertStringNotContainsString("shield/permissions/{$actor->id}\"", $body);
        $this->assertStringNotContainsString("shield/delete/{$actor->id}\"", $body);
    }

    public function testGroupFormShowsOnlyAllowedGroups(): void
    {
        $target = $this->makeUser('target', 'user');
        $path   = 'shield/permissions/' . $target->id;

        $body = (string) $this->send('GET', $path, $this->makeUser('actor', 'admin'))['response']->response()->getBody();
        $this->assertStringContainsString('value="beta"', $body);

        foreach (['superadmin', 'admin', 'developer'] as $group) {
            $this->assertStringNotContainsString('value="' . $group . '"', $body);
        }

        $body = (string) $this->send('GET', $path, $this->makeUser('boss', 'superadmin'))['response']->response()->getBody();
        $this->assertStringContainsString('value="superadmin"', $body);
    }
}
