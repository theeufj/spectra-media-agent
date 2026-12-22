<?php

namespace Tests\Fixtures;

use App\Services\AgentWork\AgentRole;

final class StockCheckRole implements AgentRole
{
    public function actions(): array
    {
        return ['check'];
    }

    public function settings(array $input): array
    {
        return ['sku' => $input['sku']];
    }

    public function target(array $settings): string
    {
        return $settings['sku'];
    }
}
