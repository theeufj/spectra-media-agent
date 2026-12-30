<?php

namespace App\Jobs\Scheduled;

use App\Models\LearnArticle;
use App\Services\Learn\HubEditorial;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class MaintainKnowledgeHub implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 1;

    public function handle(HubEditorial $editor): void
    {
        if (! config('agent_work.enabled') || config('agent_work.legacy')) {
            return;
        }

        // Recover a lost dispatch without retrying indefinitely or replacing anyone's edits.
        LearnArticle::where('queued_at', '<', now()->subHour())->whereNull('draft')->update([
            'queued_at' => null, 'generation_failed' => true, 'version' => DB::raw('version + 1'),
        ]);
        LearnArticle::live()->where('review_due_at', '>', now())
            ->select(['id', 'published', 'version', 'reviewed_roles'])->eachById(function (LearnArticle $entry) use ($editor) {
                try {
                    $editor->checkReferences($entry);
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        $due = LearnArticle::dueForRefresh()->orderBy('review_due_at')->orderBy('id')->limit(3)->pluck('id');
        foreach ($due as $id) {
            try {
                $editor->refreshIfDue($id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
