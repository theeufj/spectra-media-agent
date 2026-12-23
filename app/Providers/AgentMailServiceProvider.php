<?php

namespace App\Providers;

/** Outbound invitation mail needs the transport, not an inbound webhook. */
final class AgentMailServiceProvider extends \Resend\Laravel\ResendServiceProvider
{
    protected function registerRoutes(): void {}
}
