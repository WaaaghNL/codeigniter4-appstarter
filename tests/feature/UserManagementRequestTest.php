<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UserManagementTestCase;

/**
 * Invalid requests, CSRF and the HTML forms.
 *
 * @internal
 */
final class UserManagementRequestTest extends UserManagementTestCase
{
    public function testNoGroupSelectedRemovesAllGroups(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user', 'beta');

        $this->assertPostAccepted('shield/permissions/' . $target->id, $actor);
        $this->assertGroups([], $target);
    }

    public function testDuplicateGroupIsSavedOnce(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        $this->assertPostAccepted('shield/permissions/' . $target->id, $actor, ['groups' => ['beta', 'beta']]);
        $this->assertSame(['beta'], $this->reload($target)->getGroups());
    }

    #[DataProvider('provideInvalidGroupsAreRefusedAsAWhole')]
    public function testInvalidGroupsAreRefusedAsAWhole(mixed $groups): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        $result = $this->send('POST', 'shield/permissions/' . $target->id, $actor, ['groups' => $groups]);

        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('class="errors"', (string) $result['response']->response()->getBody());
        $this->assertGroups(['user'], $target);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideInvalidGroupsAreRefusedAsAWhole(): iterable
    {
        yield 'unknown group' => [['user', 'beta', 'does-not-exist']];

        yield 'other letter case' => [['SuperAdmin']];

        yield 'not a list' => ['superadmin'];

        yield 'nested list' => [[['superadmin']]];
    }

    #[DataProvider('provideUnknownUserGives404')]
    public function testUnknownUserGives404(string $method, string $path): void
    {
        $actor = $this->makeUser('actor', 'superadmin');

        $this->assertSame(404, $this->send($method, $path . '999999', $actor, ['groups' => ['user']])['status']);
        $this->assertSame(404, $this->send($method, $path . str_repeat('9', 30), $actor)['status']);
        // Someone without rights does not learn which IDs exist.
        $this->assertSame(403, $this->send($method, $path . '999999', null)['status']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUnknownUserGives404(): iterable
    {
        yield 'edit form' => ['GET', 'shield/edit/'];

        yield 'update' => ['POST', 'shield/update/'];

        yield 'group form' => ['GET', 'shield/permissions/'];

        yield 'save groups' => ['POST', 'shield/permissions/'];

        yield 'delete' => ['POST', 'shield/delete/'];
    }

    /**
     * @param array<string, mixed> $details
     */
    #[DataProvider('provideInvalidDetailsAreRefused')]
    public function testInvalidDetailsAreRefused(array $details): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');
        $this->makeUser('other', 'user');
        $count = $this->users()->countAllResults();

        foreach (['shield/store', 'shield/update/' . $target->id] as $path) {
            $result = $this->send('POST', $path, $actor, $details);

            $this->assertSame(422, $result['status'], $path);
            $body = (string) $result['response']->response()->getBody();
            $this->assertStringContainsString('class="errors"', $body);
            $this->assertStringNotContainsString('Another-Strong-Secret-77', $body);
        }

        $this->assertSame($count, $this->users()->countAllResults());
        $this->assertAccountUnchanged($target);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidDetailsAreRefused(): iterable
    {
        $valid = ['username' => 'fresh', 'email' => 'fresh@example.test', 'password' => 'Another-Strong-Secret-77'];

        yield 'invalid email' => [['email' => 'not-an-address'] + $valid];

        yield 'empty email' => [['email' => ''] + $valid];

        yield 'email in use' => [['email' => 'OTHER@example.test'] + $valid];

        yield 'username in use' => [['username' => 'Other'] + $valid];

        yield 'invalid username' => [['username' => '<b>'] + $valid];

        yield 'short password' => [['password' => 'x1!'] + $valid];

        yield 'old default password' => [['password' => 'adminpass'] + $valid];

        yield 'password with own email' => [['password' => 'fresh@example.test'] + $valid];

        yield 'arrays' => [['username' => ['a'], 'email' => ['b'], 'password' => ['c']]];
    }

    public function testNewUserNeedsAPassword(): void
    {
        $actor = $this->makeUser('actor', 'superadmin');

        $this->assertPostStatus(422, 'shield/store', $actor, ['username' => 'fresh', 'email' => 'fresh@example.test']);
        $this->assertSame(1, $this->users()->countAllResults());
    }

    public function testEmptyPasswordKeepsThePassword(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        $this->assertPostAccepted('shield/update/' . $target->id, $actor, [
            'username' => 'target',
            'email'    => 'new@example.test',
            'password' => '',
        ]);

        $stored = $this->reload($target);
        $this->assertSame('new@example.test', $stored->email);
        $this->assertTrue(password_verify(self::PASSWORD, $stored->password_hash));
    }

    public function testDatabaseErrorSavesNothingAndIsReported(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        // The new group is inserted after the old group is removed. Let that insert fail.
        $table = db_connect()->prefixTable('auth_groups_users');
        $body  = db_connect()->DBDriver === 'SQLite3'
            ? "BEGIN SELECT RAISE(ABORT, 'secret detail'); END"
            : "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'secret detail'";
        db_connect()->query("CREATE TRIGGER refuse_insert BEFORE INSERT ON {$table} {$body}");

        try {
            $result = $this->send('POST', 'shield/permissions/' . $target->id, $actor, ['groups' => ['beta']]);
        } finally {
            db_connect()->query('DROP TRIGGER refuse_insert');
        }

        $this->assertSame(503, $result['status']);
        $this->assertStringNotContainsString('secret detail', (string) $result['response']->response()->getBody());
        $this->assertGroups(['user'], $target);

        // The connection must still work.
        $this->assertPostAccepted('shield/permissions/' . $target->id, $actor, ['groups' => ['beta']]);
        $this->assertGroups(['beta'], $target);
    }

    public function testOldDeleteUrlWithGetIsGone(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        $this->assertSame(404, $this->send('GET', 'shield/delete/' . $target->id, $actor)['status']);
        $this->assertAccountUnchanged($target);
    }

    public function testChangesWithoutCsrfTokenAreRefused(): void
    {
        $actor   = $this->makeUser('actor', 'superadmin');
        $target  = $this->makeUser('target', 'user');
        $details = ['username' => 'fresh', 'email' => 'fresh@example.test', 'password' => 'Another-Strong-Secret-77'];

        $requests = [
            'shield/store'                      => $details,
            'shield/update/' . $target->id      => $details,
            'shield/permissions/' . $target->id => ['groups' => ['superadmin']],
            'shield/delete/' . $target->id      => [],
        ];

        foreach ($requests as $path => $params) {
            $this->assertSame(403, $this->send('POST', $path, $actor, $params, false)['status'], $path);

            $wrongToken = $params + [self::CSRF_FIELD => str_repeat('0', 32)];
            $this->assertSame(403, $this->send('POST', $path, $actor, $wrongToken, false)['status'], $path);
        }

        $this->assertNull($this->users()->findByCredentials(['email' => 'fresh@example.test']));
        $this->assertAccountUnchanged($target);
    }

    public function testEveryFormHasACsrfField(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');

        foreach (['shield', 'shield/create', 'shield/edit/' . $target->id, 'shield/permissions/' . $target->id] as $path) {
            $body  = (string) $this->send('GET', $path, $actor)['response']->response()->getBody();
            $forms = substr_count($body, '<form');

            $this->assertGreaterThan(0, $forms, $path);
            $this->assertSame($forms, substr_count($body, 'name="' . self::CSRF_FIELD . '"'), $path);
        }
    }

    public function testGroupFormHasAWorkingBackLink(): void
    {
        $actor  = $this->makeUser('actor', 'superadmin');
        $target = $this->makeUser('target', 'user');
        $body   = (string) $this->send('GET', 'shield/permissions/' . $target->id, $actor)['response']->response()->getBody();

        $this->assertMatchesRegularExpression('#<a href="[^"]*/shield">Terug</a>#', $body);
    }

    public function testRefusalIsARealResponse(): void
    {
        $result = $this->send('GET', 'shield', $this->makeUser('actor', 'user'));

        $this->assertNotNull($result['response'], 'The controller must send a response, not crash.');
        $this->assertSame(403, $result['response']->response()->getStatusCode());
        $this->assertStringContainsString('<h1>403</h1>', (string) $result['response']->response()->getBody());
    }
}
