<?php

namespace App\Services\AgentWork;

/** An expected failure with a message safe for the business to read. */
final class WorkUnavailable extends \RuntimeException
{
    public function __construct(public readonly string $issueCode, string $message)
    {
        parent::__construct($message);
    }
}
