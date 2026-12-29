<?php

declare(strict_types=1);

use App\Libraries\AuthGroupSettings;
use CodeIgniter\Exceptions\ConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UserManagementTestCase;

/**
 * @internal
 */
final class AuthGroupSettingsTest extends UserManagementTestCase
{
    public function testReadsTheConfig(): void
    {
        $settings = new AuthGroupSettings();

        $this->assertContains('superadmin', $settings->groupNames());
        $this->assertContains('users.edit', $settings->permissionNames());
        $this->assertContains('users.*', $settings->permissionsOfGroup('superadmin'));
        $this->assertSame([], $settings->permissionsOfGroup('does-not-exist'));
        $this->assertSame('user', $settings->defaultGroup());
    }

    /**
     * @param callable(AuthGroupSettings): mixed $read
     */
    #[DataProvider('provideRefusesAnIncorrectType')]
    public function testRefusesAnIncorrectType(string $setting, mixed $value, callable $read): void
    {
        setting('AuthGroups.' . $setting, $value);

        $this->expectException(ConfigException::class);

        $read(new AuthGroupSettings());
    }

    /**
     * @return iterable<string, array{string, mixed, callable(AuthGroupSettings): mixed}>
     */
    public static function provideRefusesAnIncorrectType(): iterable
    {
        yield 'groups' => ['groups', 'admin', static fn (AuthGroupSettings $s): array => $s->groupNames()];

        yield 'permissions' => ['permissions', 'users.edit', static fn (AuthGroupSettings $s): array => $s->permissionNames()];

        yield 'matrix row' => ['matrix', ['admin' => 'users.*'], static fn (AuthGroupSettings $s): array => $s->permissionsOfGroup('admin')];

        yield 'matrix value' => ['matrix', ['admin' => [1]], static fn (AuthGroupSettings $s): array => $s->permissionsOfGroup('admin')];

        yield 'default group' => ['defaultGroup', 1, static fn (AuthGroupSettings $s): string => $s->defaultGroup()];
    }
}
