<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * SiteToSpend's own publications. No business, agent hire or tenant knowledge is attached.
 *
 * @property array{title:string,summary:string,sections:list<array{string,string}>}|null $draft
 * @property array{title:string,summary:string,sections:list<array{string,string}>}|null $published
 * @property array<string,string>|null $reviewed_roles
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $review_due_at
 * @property \Illuminate\Support\Carbon|null $queued_at
 * @property \Illuminate\Support\Carbon|null $generated_at
 */
final class LearnArticle extends Model
{
    public const SECTIONS = [
        'faqs' => 'FAQs', 'service-faqs' => 'Service FAQs', 'how-to' => 'How-to guides',
        'glossary' => 'Glossary', 'use-cases' => 'Business use cases',
    ];

    public const TOPICS = [
        'agents' => 'AI agents', 'mcp' => 'MCP', 'advertising' => 'Advertising', 'analytics' => 'Analytics',
        'privacy' => 'Privacy and permissions', 'hosting' => 'Hosting', 'commercial' => 'Getting started',
        'integrations' => 'Integrations', 'content' => 'Content and creative', 'seo' => 'SEO',
        'in-house' => 'In-house marketing', 'commerce' => 'Ecommerce', 'local' => 'Local listings',
    ];

    protected $fillable = ['section', 'topic', 'slug', 'brief', 'draft'];

    protected $hidden = ['draft', 'brief', 'reviewed_roles'];

    public static function minimumSections(string $section): int
    {
        return match ($section) {
            'service-faqs' => 6,
            'how-to' => 3,
            default => 1,
        };
    }

    protected function casts(): array
    {
        return [
            'reviewed_roles' => 'array', 'draft' => 'array', 'published' => 'array', 'auto_refresh' => 'boolean', 'generation_failed' => 'boolean',
            'version' => 'integer', 'queued_at' => 'datetime', 'published_at' => 'datetime',
            'generated_at' => 'datetime', 'review_due_at' => 'datetime',
        ];
    }

    public function scopeLive(Builder $query): void
    {
        $query->whereNotNull('published')->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    /** @param Builder<LearnArticle> $query */
    public function scopeDueForRefresh(Builder $query): void
    {
        $query->live()->where('auto_refresh', true)->where('review_due_at', '<=', now())
            ->whereNull('draft')->whereNull('queued_at')->where('generation_failed', false);
    }

    public function path(): string
    {
        return route('learn.show', [$this->section, $this->slug], false);
    }

    public function card(array $copy): array
    {
        $text = $copy['summary'].' '.implode(' ', array_column($copy['sections'], 1));

        return [
            'slug' => $this->slug, 'section' => $this->section, 'topic' => $this->topic,
            'title' => $copy['title'], 'summary' => $copy['summary'], 'url' => $this->path(),
            'updated' => $this->published_at?->toDateString(),
            'minutes' => max(1, (int) ceil(str_word_count($text) / 200)),
            ...($this->section === 'service-faqs' ? ['questionCount' => count($copy['sections'])] : []),
        ];
    }
}
