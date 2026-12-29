<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Exceptions\ForbiddenException;
use App\Exceptions\InvalidUserInputException;
use App\Exceptions\UserNotSavedException;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Authentication\Passwords;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Validation\ValidationInterface;
use Throwable;

/**
 * Makes the changes to users. UserManagementPolicy decides if a change is allowed.
 *
 * Each change is one transaction: it is saved completely or not at all.
 */
final class UserManager
{
    /**
     * @var BaseConnection<mixed, mixed>
     */
    private readonly BaseConnection $db;

    /**
     * @var array<string, string>
     */
    private readonly array $tables;

    public function __construct(
        private readonly UserModel $users,
        private readonly UserManagementPolicy $policy,
        private readonly AuthGroupSettings $settings = new AuthGroupSettings(),
    ) {
        $this->db     = db_connect(config('Auth')->DBGroup);
        $this->tables = config('Auth')->tables;
    }

    /**
     * @param array<string, mixed> $input username, email and password
     *
     * @throws ForbiddenException|InvalidUserInputException|UserNotSavedException
     */
    public function create(?User $actor, array $input): void
    {
        $actor = $this->policy->assertCanCreate($actor);

        $this->transaction(function () use ($actor, $input): void {
            $actor = $this->policy->assertCanCreate($this->reloadActor($actor));
            $this->policy->assertCanAssignGroup($actor, $this->settings->defaultGroup());

            $this->insert($this->validate($input));
        });
    }

    /**
     * @param array<string, mixed> $input username, email and password. An empty password keeps the old one.
     *
     * @throws ForbiddenException|InvalidUserInputException|PageNotFoundException|UserNotSavedException
     */
    public function update(?User $actor, int $id, array $input): void
    {
        $actor = $this->policy->assertCanEditUsers($actor);

        $this->transaction(function () use ($actor, $id, $input): void {
            $actor  = $this->policy->assertCanEditUsers($this->reloadActor($actor));
            $target = $this->findOrFail($id);
            $this->policy->assertCanEdit($actor, $target);

            $data = $this->validate($input, $target);

            $target->username = $data['username'];
            $target->email    = $data['email'];

            if ($data['password'] !== '') {
                $target->password = $data['password'];
            }

            $this->users->save($target);
        });
    }

    /**
     * @throws ForbiddenException|PageNotFoundException|UserNotSavedException
     */
    public function delete(?User $actor, int $id): void
    {
        $actor = $this->policy->assertCanDeleteUsers($actor);

        $this->transaction(function () use ($actor, $id): void {
            $actor  = $this->policy->assertCanDeleteUsers($this->reloadActor($actor));
            $target = $this->findOrFail($id);
            $this->policy->assertCanDelete($actor, $target, $this->countSuperadmins($id));

            $this->users->delete($id);
        });
    }

    /**
     * Gives the user exactly these groups.
     *
     * @param mixed $groups A list of group names. Null means no groups.
     *
     * @throws ForbiddenException|InvalidUserInputException|PageNotFoundException|UserNotSavedException
     */
    public function setGroups(?User $actor, int $id, mixed $groups): void
    {
        $actor = $this->policy->assertCanEditUsers($actor);

        $this->transaction(function () use ($actor, $id, $groups): void {
            $actor  = $this->policy->assertCanEditUsers($this->reloadActor($actor));
            $target = $this->findOrFail($id);
            $this->policy->assertCanChangeGroups($actor, $target);

            $groups = $this->validateGroups($groups);
            $this->policy->assertCanSetGroups($actor, $target, $groups, $this->countSuperadmins($id));

            $target->syncGroups(...$groups);
        });
    }

    /**
     * Creates the first superadmin of a new site. Only for the command line: there is no actor.
     *
     * @throws InvalidUserInputException|UserNotSavedException
     */
    public function createFirstSuperadmin(string $username, string $email, string $password): void
    {
        $this->transaction(function () use ($username, $email, $password): void {
            if ($this->hasSuperadmin()) {
                throw new InvalidUserInputException(['There is already a superadmin.']);
            }

            $this->insert($this->validate(['username' => $username, 'email' => $email, 'password' => $password]))
                ->addGroup(UserManagementPolicy::SUPERADMIN);
        });
    }

    public function hasSuperadmin(): bool
    {
        return $this->countSuperadmins() > 0;
    }

    /**
     * @throws PageNotFoundException
     */
    public function findOrFail(int $id): User
    {
        return $this->users->findById($id) ?? throw PageNotFoundException::forPageNotFound();
    }

    /**
     * Runs the work in one transaction, after all other changes to users are complete.
     *
     * The first query updates the superadmin rows, but does not change them. It locks them until
     * the end of the transaction. Thus a second request waits here, and then reads the result of
     * the first request. A plain "read, then write" would let two requests remove two superadmins.
     *
     * @param callable(): void $work
     */
    private function transaction(callable $work): void
    {
        $this->db->transException(true)->transBegin();

        try {
            $this->db->table($this->tables['groups_users'])
                ->where('group', UserManagementPolicy::SUPERADMIN)
                ->update(['group' => UserManagementPolicy::SUPERADMIN]);

            $work();

            if (! $this->db->transCommit()) {
                throw new DatabaseException('The transaction was not committed.');
            }
        } catch (DatabaseException $e) {
            $this->db->transRollback();
            log_message('error', 'User change not saved: {exception}', ['exception' => $e]);

            throw new UserNotSavedException('Opslaan is niet gelukt. Er is niets gewijzigd. Probeer het opnieuw.', 0, $e);
        } catch (Throwable $e) {
            $this->db->transRollback();

            throw $e;
        } finally {
            $this->db->transException(false)->resetTransStatus();
        }
    }

    /**
     * The rights of the actor can change while the request waits for the lock.
     */
    private function reloadActor(User $actor): ?User
    {
        $actor = $this->users->findById((int) $actor->id);

        return $actor?->isBanned() === false ? $actor : null;
    }

    /**
     * Counts the superadmins that can log in.
     */
    private function countSuperadmins(?int $exceptUserId = null): int
    {
        $users  = $this->tables['users'];
        $groups = $this->tables['groups_users'];

        $builder = $this->db->table($groups)
            ->join($users, "{$users}.id = {$groups}.user_id")
            ->where("{$groups}.group", UserManagementPolicy::SUPERADMIN)
            ->where("{$users}.deleted_at", null)
            ->groupStart()
            ->where("{$users}.status", null)
            ->orWhere("{$users}.status !=", 'banned')
            ->groupEnd();

        if ($exceptUserId !== null) {
            $builder->where("{$users}.id !=", $exceptUserId);
        }

        return (int) $builder->countAllResults();
    }

    /**
     * @param array{username: string, email: string, password: string} $data
     */
    private function insert(array $data): User
    {
        $this->users->save($this->users->createNewUser($data + ['active' => true]));

        $user = $this->findOrFail((int) $this->users->getInsertID());
        $this->users->addToDefaultGroup($user);

        return $user;
    }

    /**
     * @param array<string, mixed> $input
     * @param User|null            $target The existing user, or null for a new user.
     *
     * @return array{username: string, email: string, password: string}
     *
     * @throws InvalidUserInputException
     */
    private function validate(array $input, ?User $target = null): array
    {
        $data = [];

        foreach (['username', 'email', 'password'] as $field) {
            $value = $input[$field] ?? '';

            if (! is_string($value)) {
                throw new InvalidUserInputException([$field => 'De invoer is ongeldig.']);
            }

            $data[$field] = $value;
        }

        /** @var ValidationInterface $validation */
        $validation = service('validation', null, false);
        $validation->setRules([
            'username' => config('Auth')->usernameValidationRules,
            'email'    => config('Auth')->emailValidationRules,
            'password' => [
                'label'  => 'Auth.password',
                'rules'  => [$target instanceof User ? 'permit_empty' : 'required', Passwords::getMaxLengthRule()],
                'errors' => ['max_byte' => 'Auth.errorPasswordTooLongBytes'],
            ],
        ]);
        $validation->run($data);

        $errors = $validation->getErrors();

        if (! isset($errors['username']) && $this->isUsernameTaken($data['username'], $target)) {
            $errors['username'] = 'Deze gebruikersnaam is al in gebruik.';
        }

        if (! isset($errors['email']) && $this->isEmailTaken($data['email'], $target)) {
            $errors['email'] = 'Dit e-mailadres is al in gebruik.';
        }

        if (! isset($errors['password']) && $data['password'] !== '') {
            // Compare with the details of this account, not with those of the logged-in user.
            $result = service('passwords')->check($data['password'], $this->users->createNewUser($data));

            if (! $result->isOK()) {
                $errors['password'] = (string) $result->reason();
            }
        }

        return $errors === [] ? $data : throw new InvalidUserInputException($errors);
    }

    /**
     * @return list<string>
     *
     * @throws InvalidUserInputException
     */
    private function validateGroups(mixed $groups): array
    {
        $groups ??= [];
        $known = $this->settings->groupNames();
        $names = [];

        // A value that is not a list becomes a list with one invalid item.
        foreach (is_array($groups) ? $groups : [$groups] as $group) {
            if (! is_array($groups) || ! is_string($group) || ! in_array($group, $known, true)) {
                throw new InvalidUserInputException(['groups' => 'De gekozen groepen zijn ongeldig. Er is niets gewijzigd.']);
            }

            $names[] = $group;
        }

        return array_values(array_unique($names));
    }

    /**
     * Deleted users count too: the database keeps their username and email.
     */
    private function isUsernameTaken(string $username, ?User $target): bool
    {
        return $this->isTaken($this->tables['users'], 'username', $username, 'id', $target);
    }

    private function isEmailTaken(string $email, ?User $target): bool
    {
        return $this->isTaken(
            $this->tables['identities'],
            'secret',
            $email,
            'user_id',
            $target,
            ['type' => Session::ID_TYPE_EMAIL_PASSWORD],
        );
    }

    /**
     * Shield ignores letter case at login, so compare without letter case.
     *
     * @param array<string, string> $where
     */
    private function isTaken(string $table, string $column, string $value, string $userColumn, ?User $target, array $where = []): bool
    {
        $builder = $this->db->table($table)
            ->where($where)
            ->where('LOWER(' . $this->db->protectIdentifiers("{$table}.{$column}") . ')', strtolower($value));

        if ($target instanceof User) {
            $builder->where("{$userColumn} !=", $target->id);
        }

        return $builder->countAllResults() > 0;
    }
}
