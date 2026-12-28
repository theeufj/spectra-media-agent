<?php

namespace App\Console\Commands;

use App\Services\AgentWork\DeliveryHealth;
use Illuminate\Console\Command;

final class CheckAgentDelivery extends Command
{
    protected $signature = 'agents:delivery-health';

    protected $description = 'Check for missed dispatches and stalled agent work independently of the scheduler';

    public function handle(): int
    {
        $result = DeliveryHealth::check();
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $result['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
