<?php

namespace App\Jobs;

use App\Services\AgentWork\DeliveryRecovery;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RecoverAgentDelivery implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct(public int $customerId) {}

    public function uniqueId(): string
    {
        return (string) $this->customerId;
    }

    public function handle(DeliveryRecovery $recovery): void
    {
        $recovery->process($this->customerId);
    }
}
