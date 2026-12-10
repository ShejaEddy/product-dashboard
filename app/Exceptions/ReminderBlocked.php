<?php

namespace App\Exceptions;

use RuntimeException;

class ReminderBlocked extends RuntimeException
{
    public function __construct(public readonly string $reasonCode, array $context = [])
    {
        parent::__construct('[REMINDER_'.strtoupper($reasonCode).'] '.__('errors.'.$reasonCode, $context));
    }
}
