<?php

declare(strict_types=1);

namespace App\Exceptions;

use CodeIgniter\Exceptions\HTTPExceptionInterface;
use CodeIgniter\Exceptions\RuntimeException;
use CodeIgniter\HTTP\ResponsableInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The user has no right to do this. The framework sends getResponse() to the browser.
 */
final class ForbiddenException extends RuntimeException implements HTTPExceptionInterface, ResponsableInterface
{
    /**
     * @var int
     */
    protected $code = ResponseInterface::HTTP_FORBIDDEN;

    public function getResponse(): ResponseInterface
    {
        return service('response')
            ->setStatusCode(ResponseInterface::HTTP_FORBIDDEN)
            ->setBody(view('errors/html/error_403', ['message' => $this->getMessage()]));
    }
}
