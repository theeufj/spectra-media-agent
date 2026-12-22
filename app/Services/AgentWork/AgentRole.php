<?php

namespace App\Services\AgentWork;

interface AgentRole
{
    /** @return list<string> */
    public function actions(): array;

    /** Validate input and return only the settings the owner can configure. */
    public function settings(array $input): array;

    /** Resolve the approved target from saved settings, never from a run request. */
    public function target(array $settings): string;
}
