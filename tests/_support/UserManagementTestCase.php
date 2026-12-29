<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Config\Factories;
use CodeIgniter\Exceptions\HTTPExceptionInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Throwable;

/**
 * Shared helpers for the user management tests.
 *
 * Every request goes through the real routes, filters and session login.
 */
abstract class UserManagementTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected const CSRF_FIELD = 'csrf_test_name';
    protected const CSRF_TOKEN = '0123456789abcdef0123456789abcdef';
    protected const PASSWORD   = 'Correct-Horse-42-Battery';

    /**
     * Run the migrations of all namespaces (App, Shield, Settings).
     *
     * @var string|null
     */
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        // Cheap hashes keep the suite fast.
        config('Auth')->hashCost = 4;
        $this->resetServicesBetweenRequests();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Factories::reset('config');
        $this->resetServicesBetweenRequests();
    }

    /**
     * Creates a user with exactly the given groups.
     */
    protected function makeUser(string $name, string ...$groups): User
    {
        $model = $this->users();
        $model->save(new User([
            'username' => $name,
            'email'    => $name . '@example.test',
            'password' => self::PASSWORD,
            'active'   => 1,
        ]));

        $user = $model->findById($model->getInsertID());

        return $user->syncGroups(...$groups);
    }

    /**
     * Sends a request as the given user, or as a visitor when $actor is null.
     * A valid CSRF token is added to a POST, unless $withToken is false.
     *
     * @param array<string, mixed> $params
     *
     * @return array{status: int, response: TestResponse|null}
     */
    protected function send(string $method, string $path, ?User $actor, array $params = [], bool $withToken = true): array
    {
        $this->resetServicesBetweenRequests();

        $session = [self::CSRF_FIELD => self::CSRF_TOKEN];

        if ($actor instanceof User) {
            $session['user'] = ['id' => $actor->id];
        }

        if ($method === 'POST' && $withToken) {
            $params[self::CSRF_FIELD] = self::CSRF_TOKEN;
        }

        $level = ob_get_level();

        try {
            $response = $this->withSession($session)->call($method, $path, $params);

            return ['status' => $response->response()->getStatusCode(), 'response' => $response];
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            // This is the status code that the framework exception handler sends.
            return ['status' => $e instanceof HTTPExceptionInterface ? $e->getCode() : 500, 'response' => null];
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function assertPostStatus(int $status, string $path, ?User $actor, array $params = []): void
    {
        $this->assertSame($status, $this->send('POST', $path, $actor, $params)['status'], 'POST ' . $path);
    }

    /**
     * Asserts that an accepted change redirects to the user list.
     *
     * @param array<string, mixed> $params
     */
    protected function assertPostAccepted(string $path, ?User $actor, array $params = []): void
    {
        $result = $this->send('POST', $path, $actor, $params);

        $this->assertContains($result['status'], [302, 303], 'POST ' . $path);
        $this->assertStringEndsWith('/shield', $result['response']->response()->getHeaderLine('Location'));
        $this->assertArrayNotHasKey('error', $_SESSION);
    }

    protected function users(): UserModel
    {
        return auth()->getProvider();
    }

    /**
     * Reads the user from the database, without cached groups or identities.
     */
    protected function reload(User $user): ?User
    {
        return $this->users()->findById($user->id);
    }

    /**
     * @param list<string> $groups
     */
    protected function assertGroups(array $groups, User $user): void
    {
        $this->assertEqualsCanonicalizing($groups, $this->reload($user)->getGroups());
    }

    /**
     * Asserts that the login details in the database are still those of makeUser().
     */
    protected function assertAccountUnchanged(User $user): void
    {
        $stored = $this->reload($user);

        $this->assertNotNull($stored, 'The user was deleted.');
        $this->assertSame($user->username, $stored->username);
        $this->assertSame($user->username . '@example.test', $stored->email);
        $this->assertTrue(password_verify(self::PASSWORD, $stored->password_hash));
        $this->assertEqualsCanonicalizing($user->getGroups(), $stored->getGroups());
    }

    /**
     * Each web request starts with fresh services. Do the same here.
     */
    private function resetServicesBetweenRequests(): void
    {
        foreach (['auth', 'security', 'session', 'response', 'passwords'] as $service) {
            Services::resetSingle($service);
        }

        $this->mockSession();
    }
}
