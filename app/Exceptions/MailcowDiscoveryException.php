<?php

namespace App\Exceptions;

use RuntimeException;

class MailcowDiscoveryException extends RuntimeException
{
    public static function incomplete(): self
    {
        return new self('Mailcow returned an invalid or incomplete inventory. Try refreshing again.');
    }
}
