<?php

namespace App\Jobs;

use App\Models\LearnArticle;
use App\Services\AgentWork\ContentMarketingManager;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Learn\HubEditorial;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Validation\ValidationException;

final class DraftLearnArticle implements ShouldQueue
{
    use Queueable;

    public int $timeout = 70;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $articleId, public int $version) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("hub:{$this->articleId}:{$this->version}"))->dontRelease()->expireAfter(90)];
    }

    public function handle(HubEditorial $editor, ContentMarketingManager $writer): void
    {
        $entry = $this->pending()->first();
        if (! $entry) {
            return;
        }
        if (! config('agent_work.enabled')) {
            $this->failed();

            return;
        }

        try {
            $suggestions = $entry->published
                ? array_column($editor->check($entry, $entry->published)['issues'], 'recommendation') : [];
            $copy = $writer->writeHubDraft($entry->section, LearnArticle::TOPICS[$entry->topic],
                $entry->brief, $entry->published, $suggestions, $editor->references($entry->published, $entry->brief));
            $draft = $editor->validateCopy($entry->section, $copy);
        } catch (WorkUnavailable|ValidationException|\JsonException) {
            // Keep invalid provider text out of logs, failed job payloads and public responses.
            $this->failed();

            return;
        }

        // The review may have been cancelled or restarted during the provider request.
        $this->pending()->update([
            'draft' => json_encode($draft, JSON_THROW_ON_ERROR),
            'queued_at' => null, 'generated_at' => now(), 'version' => $this->version + 1,
        ]);
    }

    public function failed(?\Throwable $error = null): void
    {
        $this->pending()->update(['generation_failed' => true, 'queued_at' => null, 'version' => $this->version + 1]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<LearnArticle> */
    private function pending(): \Illuminate\Database\Eloquent\Builder
    {
        return LearnArticle::whereKey($this->articleId)->where('version', $this->version)
            ->whereNotNull('queued_at')->whereNull('draft');
    }
}
