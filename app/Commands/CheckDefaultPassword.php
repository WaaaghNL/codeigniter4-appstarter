<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\DefaultPasswordValidator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Shield\Authentication\Authenticators\Session;

/**
 * Reports accounts that still have the public password of older versions. It changes nothing.
 */
final class CheckDefaultPassword extends BaseCommand
{
    private const BATCH_SIZE = 100;

    protected $group       = 'Users';
    protected $name        = 'users:check-default-password';
    protected $description = 'Reports accounts that still have the old default password. Changes nothing.';
    protected $usage       = 'users:check-default-password';

    /**
     * @param array<int|string, string|null> $params
     *
     * @return int EXIT_ERROR when there are unsafe accounts
     */
    public function run(array $params): int
    {
        $rows = [];

        foreach ($this->accounts() as $account) {
            if (service('passwords')->verify(DefaultPasswordValidator::OLD_DEFAULT_PASSWORD, (string) $account['hash'])) {
                $rows[] = [
                    $account['user_id'],
                    $account['username'] ?? '',
                    $account['email'],
                    implode(', ', $this->groups((int) $account['user_id'])),
                    $account['deleted_at'] === null ? 'no' : 'yes',
                ];
            }
        }

        if ($rows === []) {
            CLI::write('No account has the old default password.', 'green');

            return EXIT_SUCCESS;
        }

        CLI::error('These accounts still have the old default password. Change these passwords now.');
        CLI::table($rows, ['ID', 'Username', 'Email', 'Groups', 'Deleted']);
        CLI::write('This command did not change anything.');

        return EXIT_ERROR;
    }

    /**
     * Reads all accounts with a password, also the deleted ones, in small batches.
     *
     * @return iterable<array<string, int|string|null>>
     */
    private function accounts(): iterable
    {
        $tables     = config('Auth')->tables;
        $users      = $tables['users'];
        $identities = $tables['identities'];
        $lastId     = 0;

        do {
            $batch = db_connect(config('Auth')->DBGroup)->table($identities)
                ->select("{$identities}.id, {$identities}.user_id, {$identities}.secret AS email, {$identities}.secret2 AS hash")
                ->select("{$users}.username, {$users}.deleted_at")
                ->join($users, "{$users}.id = {$identities}.user_id")
                ->where("{$identities}.type", Session::ID_TYPE_EMAIL_PASSWORD)
                ->where("{$identities}.id >", $lastId)
                ->orderBy("{$identities}.id")
                ->limit(self::BATCH_SIZE)
                ->get()
                ->getResultArray();

            foreach ($batch as $account) {
                $lastId = (int) $account['id'];

                yield $account;
            }
        } while ($batch !== []);
    }

    /**
     * @return list<string>
     */
    private function groups(int $userId): array
    {
        $rows = db_connect(config('Auth')->DBGroup)->table(config('Auth')->tables['groups_users'])
            ->where('user_id', $userId)
            ->get()
            ->getResultArray();

        return array_column($rows, 'group');
    }
}
