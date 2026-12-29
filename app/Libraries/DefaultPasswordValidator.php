<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\Shield\Authentication\Passwords\BaseValidator;
use CodeIgniter\Shield\Authentication\Passwords\ValidatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Result;

/**
 * Refuses the password that older versions of this starter gave to the first superadmin.
 */
final class DefaultPasswordValidator extends BaseValidator implements ValidatorInterface
{
    /**
     * This password is public. Never use it for an account.
     */
    public const OLD_DEFAULT_PASSWORD = 'adminpass';

    public function check(string $password, ?User $user = null): Result
    {
        $isSafe = strtolower($password) !== self::OLD_DEFAULT_PASSWORD;

        return new Result([
            'success' => $isSafe,
            'reason'  => $isSafe ? null : lang('Auth.errorPasswordCommon'),
        ]);
    }
}
