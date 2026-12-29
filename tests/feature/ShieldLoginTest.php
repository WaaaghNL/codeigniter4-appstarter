<?php

declare(strict_types=1);

use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\Mock\MockEmail;
use Config\Email;
use Config\Services;
use Tests\Support\UserManagementTestCase;

/**
 * The Shield forms must keep working with CSRF protection.
 *
 * @internal
 */
final class ShieldLoginTest extends UserManagementTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->makeUser('someone', 'user');
    }

    public function testShieldFormsHaveACsrfField(): void
    {
        config('Auth')->allowRegistration = true;

        foreach (['login', 'login/magic-link', 'register'] as $path) {
            $body = (string) $this->send('GET', $path, null)['response']->response()->getBody();
            $this->assertStringContainsString('name="' . self::CSRF_FIELD . '" value="' . self::CSRF_TOKEN . '"', $body, $path);
        }
    }

    public function testLoginWithToken(): void
    {
        $result = $this->send('POST', 'login', null, $this->credentials());

        $this->assertContains($result['status'], [302, 303]);
        $this->assertSame($this->user->id, $_SESSION['user']['id'] ?? null);
    }

    public function testLoginWithoutTokenIsRefused(): void
    {
        $this->assertSame(403, $this->send('POST', 'login', null, $this->credentials(), false)['status']);
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    public function testMagicLink(): void
    {
        config('Email')->fromEmail = 'app@example.test';

        $sent = null;
        Events::on('email', static function (array $archive) use (&$sent): void {
            $sent = $archive;
        });
        Services::injectMock('email', new MockEmail(config(Email::class)));

        $email = ['email' => $this->user->email];
        $this->assertSame(403, $this->send('POST', 'login/magic-link', null, $email, false)['status']);
        $this->assertNull($sent);

        $this->assertSame(200, $this->send('POST', 'login/magic-link', null, $email)['status']);
        $this->assertSame(1, preg_match('#verify-magic-link\?token=(\w+)#', $sent['body'] ?? '', $match));

        $result = $this->send('GET', 'login/verify-magic-link?token=' . $match[1], null);

        $this->assertContains($result['status'], [302, 303]);
        $this->assertSame($this->user->id, $_SESSION['user']['id'] ?? null);
    }

    public function testLogout(): void
    {
        $this->assertContains($this->send('GET', 'logout', $this->user)['status'], [302, 303]);
        $this->assertArrayNotHasKey('user', $_SESSION);
    }

    /**
     * @return array<string, string>
     */
    private function credentials(): array
    {
        return ['email' => $this->user->email, 'password' => self::PASSWORD];
    }
}
