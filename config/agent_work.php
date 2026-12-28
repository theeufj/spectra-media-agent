<?php

use App\Services\AgentWork\AdCreativeProducer;
use App\Services\AgentWork\CompetitorAnalyst;
use App\Services\AgentWork\ConversionManager;
use App\Services\AgentWork\PaidMediaManager;
use App\Services\AgentWork\ReportingAnalyst;
use App\Services\AgentWork\SeoAuditor;
use App\Services\AgentWork\TagManager;

return [
    // The retired application is available only in the archival regression suite.
    'legacy' => false,
    'enabled' => env('AGENT_WORK_ENABLED', true),
    'customer_ids' => [],
    'roles' => [
        'seo_auditor' => SeoAuditor::class,
        'tag_manager' => TagManager::class,
        'conversion_manager' => ConversionManager::class,
        'reporting_analyst' => ReportingAnalyst::class,
        'paid_media_manager' => PaidMediaManager::class,
        'competitor_analyst' => CompetitorAnalyst::class,
        'ad_creative_producer' => AdCreativeProducer::class,
        'crm_lifecycle_manager' => \App\Services\AgentWork\CrmLifecycleManager::class,
        'social_media_manager' => \App\Services\AgentWork\SocialMediaManager::class,
        'content_marketing_manager' => \App\Services\AgentWork\ContentMarketingManager::class,
    ],
];
