<?php

declare(strict_types=1);

namespace App\Exceptions;

use CodeIgniter\Exceptions\RuntimeException;

/**
 * The database refused the change. Nothing was saved. The log has the details.
 */
final class UserNotSavedException extends RuntimeException
{
}
