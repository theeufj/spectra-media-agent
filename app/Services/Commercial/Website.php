<?php

namespace App\Services\Commercial;

use App\Models\LearnArticle;
use App\Services\AgentWork\AgentCatalogue;
use App\Support\PublicSeo;
use Illuminate\Http\Request;

final class Website
{
    public const SERVICES = ServiceCatalogue::SERVICES;

    public static function available(Request $request): bool
    {
        return PublicSeo::normalizedHost($request) === config('public_seo.shared_host')
            || (app()->environment('local', 'testing') && in_array($request->getHost(), ['localhost', '127.0.0.1'], true));
    }

    public static function cards(): array
    {
        $cards = [];
        foreach (self::SERVICES as $slug => $service) {
            $cards[] = [
                'slug' => $slug, 'url' => route('commercial.service', $slug, false),
                'name' => $service['name'], 'summary' => $service['summary'],
            ];
        }

        return $cards;
    }

    public static function paths(): array
    {
        return [
            route('commercial.services', [], false),
            ...array_column(self::cards(), 'url'),
            route('commercial.agents', [], false),
            route('commercial.consultation', [], false),
        ];
    }

    public static function page(string $title, string $heading, string $intro, string $path, string $type = 'WebPage'): array
    {
        $canonical = rtrim(PublicSeo::sharedUrl($path), '/');

        return [
            'commercial' => true, 'services' => self::cards(), 'heading' => $heading, 'intro' => $intro,
            'meta' => [
                'title' => $title.' | SiteToSpend', 'description' => $intro, 'canonical' => $canonical, 'ogType' => 'website',
                'schema' => [
                    '@context' => 'https://schema.org', '@type' => $type, 'url' => $canonical,
                    'name' => $title, 'description' => $intro,
                    ($type === 'Service' ? 'provider' : 'publisher') => ['@type' => 'Organization', 'name' => 'SiteToSpend', 'url' => PublicSeo::sharedUrl('/')],
                ],
            ],
        ];
    }

    public function __construct(private readonly AgentCatalogue $catalogue) {}

    public function agents(): array
    {
        return [
            ['key' => 'marketing_manager', 'name' => $this->catalogue->name('marketing_manager'),
                'description' => 'Turns your question into a plan, delegates to the specialists you’ve assigned and brings their findings back for review.'],
            ...$this->catalogue->publicRoles(),
        ];
    }

    public function service(string $slug): array
    {
        abort_unless(isset(self::SERVICES[$slug]), 404);
        $service = self::SERVICES[$slug];
        $agents = collect($this->agents())->keyBy('key');
        $cards = collect(self::cards())->keyBy('slug');

        // Service copy is independent of publication. Only show approved answers that are still live.
        $faq = LearnArticle::live()->where('section', 'service-faqs')->where('slug', $slug)
            ->first(['section', 'slug', 'published']);

        return [
            ...$service, 'slug' => $slug, 'url' => $cards->get($slug)['url'],
            'agents' => array_map(fn ($key) => $agents->get($key), $service['agents']),
            'related' => array_map(fn ($key) => $cards->get($key), $service['related']),
            'faqUrl' => $faq?->path(), 'faqs' => array_slice($faq?->published['sections'] ?? [], 0, 3),
        ];
    }
}
