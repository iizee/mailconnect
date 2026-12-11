<?php

namespace App\Exceptions;

use RuntimeException;

class MailcowCredentialException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $definitelyRejected = false)
    {
        parent::__construct($message);
    }
}
