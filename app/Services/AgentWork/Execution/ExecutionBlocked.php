<?php

namespace App\Services\AgentWork\Execution;

/** Only before the first write, when the operation is known to have had no effect. */
final class ExecutionBlocked extends \RuntimeException {}
