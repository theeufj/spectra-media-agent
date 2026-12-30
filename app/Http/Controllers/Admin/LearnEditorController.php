<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LearnArticle;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Learn\HubEditorial;
use App\Services\Learn\HubSearchMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class LearnEditorController extends Controller
{
    private const BRIEF = ['string', 'min:20', 'max:3000', 'not_regex:~[<>@]|://|www\.|(?:^|\s)(?:sk-|Bearer\s)\S{10,}~iu'];

    public function __construct(private HubEditorial $editor) {}

    public function index(Request $request, ?LearnArticle $article = null): Response
    {
        $this->verifyEditor($request);
        $entries = LearnArticle::orderByDesc('updated_at')->orderBy('id')->get();
        $selected = null;
        if ($article) {
            $copy = $article->draft ?? $article->published;
            try {
                $seo = $copy ? $this->editor->check($article, $copy) : null;
            } catch (WorkUnavailable) {
                $seo = null;
            }
            $current = $this->editor->references($article->published);
            $selected = $this->summary($article) + [
                'references' => $current + $this->editor->references($article->draft, $article->brief),
                'roles_changed' => $article->published && $article->reviewed_roles !== null && $article->reviewed_roles != $current,
                'version' => $article->version, 'brief' => $article->brief ?? '', 'url' => $article->path(),
                'draft' => $article->draft, 'published' => $article->published, 'seo' => $seo,
                'review_due_at' => $article->review_due_at?->toDateString(),
                'generated_at' => $article->generated_at?->toDateString(),
            ];
        }

        return Inertia::render('Agents/KnowledgeEditor', [
            'sections' => LearnArticle::SECTIONS, 'topics' => LearnArticle::TOPICS,
            'monitor' => fn () => app(HubSearchMonitor::class)->latest(),
            'entries' => $entries->map($this->summary(...)), 'selected' => $selected,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->verifyEditor($request);
        $data = $request->validate([
            'section' => ['required', 'string', Rule::in(array_keys(LearnArticle::SECTIONS))],
            'topic' => ['required', 'string', Rule::in(array_keys(LearnArticle::TOPICS))],
            'slug' => ['bail', 'required', 'string', 'max:110', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',
                Rule::unique('learn_articles')->where('section', (string) $request->string('section'))],
            'brief' => ['required', ...self::BRIEF],
        ], ['brief.not_regex' => 'Use public facts only, without links, markup, contact details or credentials.']);
        $entry = DB::transaction(function () use ($data) {
            $entry = LearnArticle::create($data);
            $this->editor->queue($entry);

            return $entry;
        });

        return to_route('admin.learn.edit', $entry)->with('success', 'The Content Marketing Manager will prepare a private draft.');
    }

    public function update(Request $request, LearnArticle $article): RedirectResponse
    {
        $this->verifyEditor($request);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'string', Rule::in(['save', 'generate', 'publish', 'discard', 'withdraw', 'toggle', 'reviewed', 'cancel'])],
            'draft' => ['required_if:action,save', 'prohibited_unless:action,save', 'array'],
            'brief' => ['prohibited_unless:action,save,generate', 'nullable', ...self::BRIEF],
        ], ['brief.not_regex' => 'Use public facts only, without links, markup, contact details or credentials.']);
        DB::transaction(function () use ($article, $data) {
            $this->editor->update(LearnArticle::lockForUpdate()->findOrFail($article->id), $data);
        });

        return to_route('admin.learn.edit', $article)->with('success', match ($data['action']) {
            'publish' => 'Article published.',
            'withdraw' => 'Article withdrawn. A private draft is available.',
            'generate' => 'Private draft requested.',
            'save' => 'Private draft saved.',
            'cancel' => 'Generation cancelled. Automatic refresh is off.',
            'discard' => 'Draft discarded.',
            default => 'Review settings saved.',
        });
    }

    private function verifyEditor(Request $request): void
    {
        abort_if($request->user()->banned_at || $request->session()->has('impersonate_user_id'), 403);
    }

    private function summary(LearnArticle $entry): array
    {
        return $entry->only(['id', 'slug', 'section', 'topic', 'auto_refresh']) + [
            'title' => $entry->draft['title'] ?? $entry->published['title'] ?? $entry->slug,
            'live' => (bool) $entry->published,
            'due' => (bool) $entry->review_due_at?->isPast(),
            'status' => match (true) {
                (bool) $entry->queued_at => 'queued',
                $entry->generation_failed => 'failed',
                (bool) $entry->draft => 'draft',
                (bool) $entry->published => 'live',
                default => 'empty',
            },
        ];
    }
}
