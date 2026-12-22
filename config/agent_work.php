<?php

use App\Services\AgentWork\AdCreativeProducer;
use App\Services\AgentWork\CompetitorAnalyst;
use App\Services\AgentWork\ConversionManager;
use App\Services\AgentWork\PaidMediaManager;
use App\Services\AgentWork\ReportingAnalyst;
use App\Services\AgentWork\SeoAuditor;
use App\Services\AgentWork\TagManager;

return [
    'enabled' => env('AGENT_WORK_ENABLED', false),
    'customer_ids' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('AGENT_WORK_CUSTOMER_IDS', ''))),
        static fn (string $id) => ctype_digit($id) && (int) $id > 0,
    )),
    'roles' => [
        'seo_auditor' => SeoAuditor::class,
        'tag_manager' => TagManager::class,
        'conversion_manager' => ConversionManager::class,
        'reporting_analyst' => ReportingAnalyst::class,
        'paid_media_manager' => PaidMediaManager::class,
        'competitor_analyst' => CompetitorAnalyst::class,
        'ad_creative_producer' => AdCreativeProducer::class,
    ],
];
