<?php

namespace App\Jobs;

use App\Services\AgentWork\NativeImports;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ImportAgentSource implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $sourceId) {}

    public function uniqueId(): string
    {
        return $this->customerId.':'.$this->sourceId;
    }

    public function handle(NativeImports $imports): void
    {
        $imports->run($this->customerId, $this->sourceId);
    }
}
