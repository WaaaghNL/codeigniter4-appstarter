<?php

declare(strict_types=1);

use CodeIgniter\Config\Factories;
use CodeIgniter\Database\Config as DatabaseConnections;
use CodeIgniter\Shield\Entities\User;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UserManagementTestCase;

/**
 * There must always be a superadmin, also with two requests at the same time.
 *
 * A second process makes the other request. SQLite thus needs a database file here,
 * because a second process cannot open a database in memory.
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

        if ($this->usesSqlite()) {
            config(Database::class)->tests['database']    = $this->databaseFile;
            config(Database::class)->tests['busyTimeout'] = 10_000;
        }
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
     * Superadmin "first" removes "second", while "second" removes "first".
     *
     * @param array<string, mixed> $params
     */
    #[DataProvider('provideTwoSuperadminsCannotRemoveEachOther')]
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
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideTwoSuperadminsCannotRemoveEachOther(): iterable
    {
        $delete = 'UPDATE db_users SET deleted_at = \'2026-01-01 00:00:00\' WHERE id = %d';
        $demote = 'DELETE FROM db_auth_groups_users WHERE user_id = %d';

        yield 'both delete' => ['shield/delete/', [], $delete];

        yield 'both take the group' => ['shield/permissions/', ['groups' => ['user']], $demote];

        yield 'one deletes, one takes the group' => ['shield/delete/', [], $demote];
    }

    /**
     * @return resource
     */
    private function startOtherRequest(string $sql)
    {
        // UserManager also starts each change with this lock.
        $quote = $this->usesSqlite() ? '"' : '`';
        $lock  = "UPDATE db_auth_groups_users SET {$quote}group{$quote} = 'superadmin' WHERE {$quote}group{$quote} = 'superadmin'";

        $connect = $this->usesSqlite()
            ? '$db = new SQLite3($c["database"]); $db->enableExceptions(true); $db->busyTimeout(5000); $run = $db->exec(...);'
                . '$run("BEGIN IMMEDIATE");'
            : '$db = new mysqli($c["hostname"], $c["username"], $c["password"], $c["database"], (int) $c["port"]); $run = $db->query(...);'
                . '$run("START TRANSACTION");';
        $code = '$c = json_decode($argv[1], true);' . $connect
            . '$run($argv[4]); $run($argv[2]); echo "ready\n"; usleep((int) $argv[3]); $run("COMMIT");';

        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', json_encode(config(Database::class)->tests, JSON_THROW_ON_ERROR), $sql, (string) self::LOCK_MICROSECONDS, $lock],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]));

        return $process;
    }

    private function usesSqlite(): bool
    {
        return config(Database::class)->tests['DBDriver'] === 'SQLite3';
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
