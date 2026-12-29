<?php

declare(strict_types=1);

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Config as DatabaseConnections;
use CodeIgniter\Shield\Entities\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UserManagementTestCase;

/**
 * There must always be a superadmin, also with two requests at the same time.
 *
 * This test uses a database file, because a second process must open it.
 *
 * @internal
 */
final class LastSuperadminTest extends UserManagementTestCase
{
    private const LOCK_MICROSECONDS = 500_000;

    private string $databaseFile;

    protected function setUp(): void
    {
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'superadmin');
        $this->disconnect();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->disconnect();
        unlink($this->databaseFile);
    }

    /**
     * The parent setUp() creates new config objects. Select the file directly after that.
     */
    protected function resetFactories(): void
    {
        parent::resetFactories();

        config('Database')->tests['database']    = $this->databaseFile;
        config('Database')->tests['busyTimeout'] = 10_000;
    }

    public function testOnlySuperadminStays(): void
    {
        config('AuthGroups')->matrix['developer'][] = 'users.manage-admins';
        config('AuthGroups')->matrix['developer'][] = 'users.delete';

        $last = $this->makeUser('last', 'superadmin');

        foreach ([$last, $this->makeUser('manager', 'admin'), $this->makeUser('dev', 'developer')] as $actor) {
            $this->assertPostStatus(403, 'shield/delete/' . $last->id, $actor);
            $this->assertPostStatus(403, 'shield/permissions/' . $last->id, $actor, ['groups' => ['user']]);
            $this->assertPostStatus(403, 'shield/permissions/' . $last->id, $actor);
        }

        $this->assertAccountUnchanged($last);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideSimultaneousRequests(): iterable
    {
        $delete = 'UPDATE db_users SET deleted_at = \'2026-01-01 00:00:00\' WHERE id = %d';
        $demote = 'DELETE FROM db_auth_groups_users WHERE user_id = %d';

        yield 'both delete' => ['shield/delete/', [], $delete];

        yield 'both take the group' => ['shield/permissions/', ['groups' => ['user']], $demote];

        yield 'one deletes, one takes the group' => ['shield/delete/', [], $demote];
    }

    /**
     * Superadmin "first" removes "second", while "second" removes "first".
     *
     * @param array<string, mixed> $params
     */
    #[DataProvider('provideSimultaneousRequests')]
    public function testTwoSuperadminsCannotRemoveEachOther(string $path, array $params, string $otherRequest): void
    {
        $first  = $this->makeUser('first', 'superadmin');
        $second = $this->makeUser('second', 'superadmin');

        // The other request has made its change, but has not committed it yet.
        $process = $this->startOtherRequest(sprintf($otherRequest, $second->id));

        $status = $this->send('POST', $path . $first->id, $second, $params)['status'];

        $this->assertSame(0, proc_close($process));
        $this->assertAccountUnchanged($first);
        $this->assertSame(403, $status);
        $stored = $this->reload($second);
        $this->assertFalse($stored instanceof User && $stored->inGroup('superadmin'), 'The other request must be saved.');
    }

    /**
     * @return resource
     */
    private function startOtherRequest(string $sql)
    {
        $code = '$db = new SQLite3($argv[1]); $db->enableExceptions(true); $db->busyTimeout(5000);'
            . '$db->exec("BEGIN IMMEDIATE"); $db->exec($argv[2]); echo "ready\n";'
            . 'usleep((int) $argv[3]); $db->exec("COMMIT");';

        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', $this->databaseFile, $sql, (string) self::LOCK_MICROSECONDS],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]));

        return $process;
    }

    private function disconnect(): void
    {
        foreach (DatabaseConnections::getConnections() as $connection) {
            $connection->close();
        }

        $this->setPrivateProperty(DatabaseConnections::class, 'instances', []);
        Factories::reset();
        $this->resetServices();
    }
}
