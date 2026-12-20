<?php

namespace App\Services;

class CalendarSyncException extends \RuntimeException
{
    // Only controlled codes, never provider responses, URLs, tokens or event bodies.
    public function __construct(public readonly string $reason, public readonly bool $reconnect = false, public readonly int $delay = 300)
    {
        parent::__construct($reason);
    }
}
