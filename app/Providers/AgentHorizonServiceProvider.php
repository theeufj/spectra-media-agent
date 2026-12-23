<?php

namespace App\Providers;

/** Use Horizon workers and metrics without exposing its separate admin console. */
final class AgentHorizonServiceProvider extends \Laravel\Horizon\HorizonServiceProvider
{
    protected function registerRoutes(): void {}
}
