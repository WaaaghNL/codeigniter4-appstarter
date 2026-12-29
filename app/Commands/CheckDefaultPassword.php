<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\DefaultPasswordValidator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;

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

        foreach ($this->users() as $user) {
            foreach ($user->getIdentities(Session::ID_TYPE_EMAIL_PASSWORD) as $identity) {
                if (! service('passwords')->verify(DefaultPasswordValidator::OLD_DEFAULT_PASSWORD, (string) $identity->secret2)) {
                    continue;
                }

                $rows[] = [
                    (string) $user->id,
                    (string) $user->username,
                    (string) $identity->secret,
                    implode(', ', array_filter($user->getGroups() ?? [], is_string(...))),
                    $user->deleted_at === null ? 'no' : 'yes',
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
     * Reads all users, also the deleted ones, in small batches.
     *
     * @return iterable<User>
     */
    private function users(): iterable
    {
        $model  = auth()->getProvider();
        $offset = 0;

        do {
            $batch = $model->withDeleted()
                ->withIdentities()
                ->withGroups()
                ->orderBy('id')
                ->findAll(self::BATCH_SIZE, $offset);

            yield from $batch;

            $offset += self::BATCH_SIZE;
        } while ($batch !== []);
    }
}
