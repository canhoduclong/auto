<?php

namespace App\Exceptions;

use RuntimeException;

class PackingSurplusException extends RuntimeException
{
    public function __construct(string $message, public readonly string $confirmation)
    {
        parent::__construct($message);
    }
}
