<?php

declare(strict_types=1);

namespace App\Commands;

use App\Exceptions\InvalidUserInputException;
use App\Exceptions\UserNotSavedException;
use App\Libraries\UserManagementPolicy;
use App\Libraries\UserManager;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Creates the first superadmin of a new site.
 */
final class CreateSuperadmin extends BaseCommand
{
    private const DEFAULT_USERNAME = 'admin';

    protected $group       = 'Users';
    protected $name        = 'users:create-superadmin';
    protected $description = 'Asks for an email address and a password, and creates the first superadmin.';
    protected $usage       = 'users:create-superadmin [--username <name>]';
    protected $options     = [
        '--username' => 'The username of the new account. Default: "admin".',
    ];

    /**
     * @param array<int|string, string|null> $params
     */
    public function run(array $params): int
    {
        $manager = new UserManager(auth()->getProvider(), new UserManagementPolicy());

        if ($manager->hasSuperadmin()) {
            CLI::error('There is already a superadmin. Log in as that user to create more accounts.');

            return EXIT_ERROR;
        }

        $username = $params['username'] ?? CLI::getOption('username') ?? self::DEFAULT_USERNAME;
        $email    = CLI::prompt('Email address');
        $password = $this->promptPassword('Password');

        if ($password !== $this->promptPassword('Repeat the password')) {
            CLI::error('The passwords are not the same. No account was created.');

            return EXIT_ERROR;
        }

        try {
            $manager->createFirstSuperadmin(
                // An option without a value is true. That is not a valid username.
                is_string($username) ? $username : '',
                $email,
                $password,
            );
        } catch (InvalidUserInputException $e) {
            foreach ($e->getErrors() as $field => $message) {
                CLI::error("{$field}: {$message}");
            }

            if (isset($e->getErrors()['username'])) {
                CLI::write('Use --username to select a different username.');
            }

            CLI::write('No account was created.');

            return EXIT_ERROR;
        } catch (UserNotSavedException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        CLI::write('The superadmin was created. You can log in now.', 'green');

        return EXIT_SUCCESS;
    }

    /**
     * Asks for a password. A Unix terminal does not show the characters.
     */
    private function promptPassword(string $label): string
    {
        $canHide = PHP_OS_FAMILY !== 'Windows' && defined('STDIN') && stream_isatty(STDIN);

        if (! $canHide) {
            return CLI::prompt($label);
        }

        $settings = trim((string) shell_exec('stty -g'));
        shell_exec('stty -echo');

        try {
            // CLI::prompt() uses readline, which turns the echo on again.
            CLI::print("{$label} : ");

            return trim((string) fgets(STDIN));
        } finally {
            shell_exec('stty ' . escapeshellarg($settings));
            CLI::newLine();
        }
    }
}
