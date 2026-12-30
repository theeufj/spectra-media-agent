<?php

namespace App\Services\Learn;

use App\Jobs\DraftLearnArticle;
use App\Models\LearnArticle;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\SeoAuditor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class HubEditorial
{
    public const PLAIN_TEXT = 'not_regex:~[<>@\p{Cc}]|://|www\.|(?:^|\s)(?:sk-|Bearer\s)\S{10,}~iu';

    public function __construct(private KnowledgeHub $hub, private SeoAuditor $auditor, private AgentCatalogue $catalogue) {}

    public function validateCopy(string $section, mixed $copy): array
    {
        $minimum = LearnArticle::minimumSections($section);
        $heading = $section === 'service-faqs' ? ['min:2', 'max:105', 'ends_with:?', 'distinct:ignore_case'] : ['max:85'];

        return Validator::make(['draft' => $copy], [
            'draft' => ['required', 'array:title,summary,sections'],
            'draft.title' => ['required', 'string', 'max:105', self::PLAIN_TEXT],
            'draft.summary' => ['required', 'string', 'min:50', 'max:230', self::PLAIN_TEXT],
            'draft.sections' => ['required', 'list', "min:{$minimum}", 'max:8'],
            'draft.sections.*' => ['required', 'list', 'size:2'],
            'draft.sections.*.0' => ['bail', 'required', 'string', ...$heading, self::PLAIN_TEXT],
            'draft.sections.*.1' => ['required', 'string', 'min:20', 'max:520', self::PLAIN_TEXT],
        ], [
            '*.not_regex' => 'Use plain text without links, markup, credentials or contact details.',
            'draft.sections.*.0.ends_with' => 'End question :position with a question mark.',
            'draft.sections.*.0.distinct' => 'Question :position is repeated. Use a different question.',
        ])->validate()['draft'];
    }

    /** Render the same source and metadata available to a crawler, without exposing a preview URL. */
    public function check(LearnArticle $entry, array $copy): array
    {
        $props = $this->hub->article($entry, $copy);
        $html = view('learn.preview', $props + [
            'sections' => [], 'related' => [], 'hubUrl' => '/learn', 'homeUrl' => '/', 'signInUrl' => '/login',
        ])->render();

        return $this->auditor->reviewDraft(PublicPage::fromHtml($html, $props['meta']['canonical']));
    }

    public function references(?array $copy, ?string $brief = null): array
    {
        $text = $copy ? implode(' ', [$copy['title'], $copy['summary'], ...array_merge(...$copy['sections'])]) : '';

        return $this->catalogue->descriptionsIn($text.' '.$brief);
    }

    /** The first sweep establishes a baseline for the shipped catalogue. Flag later changes without rewriting public copy. */
    public function checkReferences(LearnArticle $entry): void
    {
        $current = $this->references($entry->published);
        $unchanged = LearnArticle::whereKey($entry->id)->where('version', $entry->version);
        if ($entry->reviewed_roles === null) {
            $unchanged->whereNull('reviewed_roles')->toBase()->update(['reviewed_roles' => json_encode($current, JSON_THROW_ON_ERROR)]);
        } elseif ($current != $entry->reviewed_roles) {
            $unchanged->where('review_due_at', '>', now())->update(['review_due_at' => now()]);
        }
    }

    /** Caller holds the article lock. Only an explicit human action can replace public copy. */
    public function update(LearnArticle $entry, array $data): void
    {
        $action = $data['action'];
        $this->requireState($entry->version === (int) $data['version'], 'This article changed. Reload it before continuing.');
        $this->requireState(($action === 'cancel') === (bool) $entry->queued_at, 'Check the current draft status and try again.');

        switch ($action) {
            case 'save':
                $entry->draft = $this->validateCopy($entry->section, $data['draft']);
                $entry->brief = $data['brief'] ?? null;
                $entry->generation_failed = false;
                break;
            case 'generate':
                $this->requireState(! $entry->draft && ($entry->published || ! empty($data['brief'])), 'Provide facts for a new article or discard the pending draft first.');
                $entry->brief = $data['brief'] ?? null;
                $this->queue($entry);

                return;
            case 'cancel':
                $entry->queued_at = null;
                $entry->brief = null;
                $entry->auto_refresh = false;
                break;
            case 'publish':
                $this->requireState((bool) $entry->draft, 'Save a draft before publishing.');
                // Enable reviews when a page goes live. Respect an editor's opt-out on revisions.
                if ($entry->published === null) {
                    $entry->auto_refresh = true;
                }
                $entry->published = $this->validateCopy($entry->section, $entry->draft);
                $entry->published_at = now();
                $entry->reviewed_roles = $this->references($entry->published);
                // Each brief belongs to a single revision. Future refreshes start from approved public copy.
                $entry->brief = null;
                $entry->draft = null;
                $entry->review_due_at = now()->addDays(90);
                break;
            case 'discard':
                $this->requireState((bool) $entry->draft, 'There is no draft to discard.');
                $entry->draft = null;
                $entry->generated_at = null;
                $entry->brief = null;
                if ($entry->published) {
                    $entry->reviewed_roles = $this->references($entry->published);
                    $entry->review_due_at = now()->addDays(90);
                }
                break;
            case 'withdraw':
                $this->requireState($entry->published && ! $entry->draft, 'Resolve the pending draft before withdrawing this page.');
                $entry->draft = $entry->published;
                $entry->published = $entry->published_at = $entry->review_due_at = null;
                $entry->auto_refresh = false;
                $entry->generation_failed = false;
                break;
            case 'reviewed':
                $this->requireState($entry->published && ! $entry->draft, 'Resolve the pending draft before marking this page reviewed.');
                $entry->review_due_at = now()->addDays(90);
                $entry->reviewed_roles = $this->references($entry->published);
                $entry->brief = null;
                $entry->generation_failed = false;
                break;
            case 'toggle':
                $this->requireState((bool) $entry->published, 'Publish the article before scheduling reviews.');
                $entry->auto_refresh = ! $entry->auto_refresh;
                break;
            default:
                throw new \InvalidArgumentException('Unknown editorial action.');
        }
        $entry->version++;
        $entry->save();
    }

    /** Called on insertion or under lock. No automatic regeneration over pending or failed work. */
    public function queue(LearnArticle $entry): void
    {
        $this->requireState(config('agent_work.enabled') && ! $entry->queued_at && ! $entry->draft, 'Agent drafting is unavailable.');
        $entry->queued_at = now();
        $entry->generation_failed = false;
        $entry->version++;
        $entry->save();
        DraftLearnArticle::dispatch($entry->id, $entry->version)->afterCommit();
    }

    public function refreshIfDue(int $id): void
    {
        DB::transaction(function () use ($id) {
            $entry = LearnArticle::dueForRefresh()->lockForUpdate()->find($id);
            if ($entry) {
                $this->queue($entry);
            }
        });
    }

    private function requireState(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['action' => $message]);
        }
    }
}
