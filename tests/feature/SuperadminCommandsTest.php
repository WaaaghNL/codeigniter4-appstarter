<?php

declare(strict_types=1);

use App\Commands\CheckDefaultPassword;
use App\Commands\CreateSuperadmin;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\ResultInterface;
use CodeIgniter\Test\Mock\MockInputOutput;
use Tests\Support\UserManagementTestCase;

/**
 * @internal
 */
final class SuperadminCommandsTest extends UserManagementTestCase
{
    private const EMAIL = 'owner@example.test';

    private MockInputOutput $io;

    protected function setUp(): void
    {
        parent::setUp();

        $this->io = new MockInputOutput();
        CLI::setInputOutput($this->io);
    }

    protected function tearDown(): void
    {
        CLI::resetInputOutput();

        parent::tearDown();
    }

    public function testMigrationsCreateNoAccount(): void
    {
        $this->seeNumRecords(0, 'users', []);
        $this->seeNumRecords(0, 'auth_identities', []);
        $this->seeNumRecords(0, 'auth_groups_users', []);
    }

    public function testCreatesTheFirstSuperadmin(): void
    {
        $this->assertSame(EXIT_SUCCESS, $this->create(self::EMAIL, self::PASSWORD, self::PASSWORD));

        $user = $this->users()->findByCredentials(['email' => self::EMAIL]);
        $this->assertNotNull($user);
        $this->assertSame('admin', $user->username);
        $this->assertTrue($user->active);
        $this->assertGroups(['superadmin', 'user'], $user);

        // The account can log in, and can open the user list.
        $login = ['email' => self::EMAIL, 'password' => self::PASSWORD];
        $this->send('POST', 'login', null, $login);
        $this->assertSame($user->id, $this->loggedInId());
        $this->assertSame(200, $this->send('GET', 'shield', $user)['status']);
    }

    public function testUsernameOption(): void
    {
        $this->makeUser('admin', 'user');

        $this->assertSame(EXIT_ERROR, $this->create(self::EMAIL, self::PASSWORD, self::PASSWORD));
        $this->assertStringContainsString('--username', $this->io->getOutput());

        $this->io->setInputs([self::EMAIL, self::PASSWORD, self::PASSWORD]);
        $command = new CreateSuperadmin(service('logger'), service('commands'));
        $this->assertSame(EXIT_SUCCESS, $command->run(['username' => 'owner']));
        $this->assertSame('owner', $this->users()->findByCredentials(['email' => self::EMAIL])?->username);
    }

    public function testUsernameOptionWithoutValueIsRefused(): void
    {
        $server = service('superglobals');
        $argv   = $server->server('argv');
        $server->setServer('argv', ['spark', 'users:create-superadmin', '--username']);
        CLI::init();
        CLI::setInputOutput($this->io);

        try {
            $code = $this->create(self::EMAIL, self::PASSWORD, self::PASSWORD);
        } finally {
            $server->setServer('argv', is_array($argv) ? $argv : []);
            CLI::init();
        }

        $this->assertSame(EXIT_ERROR, $code);
        $this->assertStringContainsString('username:', $this->io->getOutput());
        $this->assertStringNotContainsString('email:', $this->io->getOutput());
        $this->seeNumRecords(0, 'users', []);
    }

    public function testRefusesInvalidInput(): void
    {
        $this->assertSame(EXIT_ERROR, $this->create('no-address', self::PASSWORD, self::PASSWORD));
        $this->assertSame(EXIT_ERROR, $this->create(self::EMAIL, 'adminpass', 'adminpass'));
        $this->assertSame(EXIT_ERROR, $this->create(self::EMAIL, 'short', 'short'));
        $this->assertSame(EXIT_ERROR, $this->create(self::EMAIL, '', ''));
        $this->assertSame(EXIT_ERROR, $this->create(self::EMAIL, self::PASSWORD, 'something else'));

        $this->seeNumRecords(0, 'users', []);
        $this->seeNumRecords(0, 'auth_identities', []);
    }

    public function testRefusesASecondSuperadmin(): void
    {
        $this->makeUser('boss', 'superadmin');

        // It stops before it asks for input.
        $this->assertSame(EXIT_ERROR, $this->create());
        $this->seeNumRecords(1, 'users', []);
    }

    public function testReportsAccountsWithTheOldDefaultPassword(): void
    {
        $this->makeUser('safe', 'superadmin');
        $first  = $this->makeUser('oldadmin', 'superadmin');
        $second = $this->makeUser('renamed', 'user');
        $gone   = $this->makeUser('removed', 'user');

        // Older versions accepted this password.
        foreach ([$first, $second, $gone] as $user) {
            $user->password = 'adminpass';
            $this->users()->save($user);
        }
        $this->users()->delete($gone->id);

        $before = $this->tables();
        $code   = (new CheckDefaultPassword(service('logger'), service('commands')))->run([]);
        $output = $this->io->getOutput();

        $this->assertSame(EXIT_ERROR, $code);
        $this->assertStringContainsString('oldadmin@example.test', $output);
        $this->assertStringContainsString('renamed@example.test', $output);
        $this->assertStringContainsString('removed@example.test', $output);
        $this->assertStringNotContainsString('safe@example.test', $output);
        $this->assertSame($before, $this->tables(), 'The command must not change the database.');
    }

    public function testReportsAccountsInAllBatches(): void
    {
        // The command reads 100 users at a time.
        for ($i = 1; $i <= 101; $i++) {
            $this->makeUser('user' . $i, 'user');
        }

        $last = $this->makeUser('last', 'user');

        $last->password = 'adminpass';
        $this->users()->save($last);

        $code = (new CheckDefaultPassword(service('logger'), service('commands')))->run([]);

        $this->assertSame(EXIT_ERROR, $code);
        $this->assertSame(1, substr_count($this->io->getOutput(), '@example.test'));
        $this->assertStringContainsString('last@example.test', $this->io->getOutput());
    }

    public function testReportsNothingWhenAllPasswordsAreSafe(): void
    {
        $this->makeUser('safe', 'superadmin');

        $code = (new CheckDefaultPassword(service('logger'), service('commands')))->run([]);

        $this->assertSame(EXIT_SUCCESS, $code);
        $this->assertStringNotContainsString('safe@example.test', $this->io->getOutput());
    }

    private function create(string ...$inputs): int
    {
        $this->io->setInputs(array_values($inputs));

        return (new CreateSuperadmin(service('logger'), service('commands')))->run([]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function tables(): array
    {
        $rows = [];

        foreach (['users', 'auth_identities', 'auth_groups_users'] as $table) {
            $result = $this->db->table($table)->get();
            $this->assertInstanceOf(ResultInterface::class, $result);
            $rows[$table] = $result->getResultArray();
        }

        return $rows;
    }
}
