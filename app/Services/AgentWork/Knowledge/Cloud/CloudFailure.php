<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use RuntimeException;

/** Only fixed, safe user-facing messages. Never include a provider response. */
final class CloudFailure extends RuntimeException
{
    public function __construct(string $message, public readonly bool $revoked = false)
    {
        parent::__construct($message);
    }
}
