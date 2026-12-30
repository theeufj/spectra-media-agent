<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use Carbon\CarbonImmutable;

final class ContentMarketingManager extends EditorialAgent
{
    public function actions(): array
    {
        return ['plan_content'];
    }

    protected function plan(AgentHire $hire, AgentWorkItem $item, array $topics, bool $hasContact): array
    {
        $today = CarbonImmutable::today($hire->timezone);
        $index = ($today->weekOfYear - 1) % count($topics);
        $topic = $topics[$index];
        $related = count($topics) > 1 ? $topics[($index + 1) % count($topics)] : null;
        $angle = $related ? "Explain when a customer should also consider “{$related}”." : 'Show how a first-time buyer can compare their options.';
        $next = $hasContact ? 'Test the contact path before inviting enquiries.' : 'Verify a contact method before inviting enquiries.';
        $focus = match ($today->weekOfYear % 3) {
            0 => 'How to compare your options',
            1 => 'What to prepare before getting started',
            default => 'What to ask before deciding',
        };
        [$copy, $mode] = $this->copy($hire, $item, [$topic], [
            'title' => "{$topic} — {$focus}",
            'excerpt' => "Explore {$topic}. Find out what to ask about the process, what’s included and which details to confirm before you decide.",
            'introduction' => "It’s easy to start comparing prices before you know what’s included. When considering {$topic}, write down the outcome you want first. Then ask what could change the scope and who will handle the next step.",
            'newsletter' => "Considering {$topic}? Take a moment to list what matters most to you. Ask which options meet those needs, what’s included and what you would need to arrange separately. Reply with the question you’d like us to cover next.",
        ]);

        return [
            'title' => 'Editorial brief and website drafts',
            'summary' => $mode.' for the week of '.$today->startOfWeek()->format('j M Y').'. '
                .'Review the brief against your offer and brand rules. If WordPress is connected, open Live actions to try the title, excerpt or permitted landing page copy. No page or email has changed.',
            'metrics' => [
                ['label' => 'Source topics', 'value' => (string) count($topics)],
                ['label' => 'Contact path detected', 'value' => $hasContact ? 'Yes' : 'No'],
            ],
            'findings' => [
                ['title' => 'Article brief', 'severity' => 'info',
                    'detail' => "Help a prospective buyer decide whether “{$topic}” fits their needs. Start with the outcome they want, explain inclusions and exclusions, then walk through an example with a verified result.",
                    'recommendation' => $angle.' Obtain permission for any customer story.'],
                ['title' => 'Page title', 'detail' => $copy['title'], 'draft_for' => 'title', 'severity' => 'info',
                    'recommendation' => 'Use only if the target page actually answers this question.'],
                ['title' => 'Page excerpt', 'detail' => $copy['excerpt'], 'draft_for' => 'excerpt', 'severity' => 'info',
                    'recommendation' => 'Check the preview and confirm that the theme displays this excerpt.'],
                ['title' => 'Article opening', 'detail' => $copy['introduction'], 'draft_for' => 'landing_copy', 'severity' => 'info',
                    'recommendation' => 'Add a concrete example from the business and verify the details with the service owner.'],
                ['title' => 'Editorial image brief', 'severity' => 'info', 'draft_for' => 'image',
                    'detail' => "Create a natural editorial photograph for an article about “{$topic}”. Show a detail customers would examine before deciding. Use soft daylight and a simple background. Leave room for a headline. Avoid text, logos and identifiable people.",
                    'recommendation' => 'Check that the image accurately represents your offer and write alt text for the final selection.'],
                ['title' => 'Newsletter adaptation', 'detail' => $copy['newsletter'], 'severity' => 'info',
                    'recommendation' => 'Prepare a separate draft for opted-in subscribers. '.$next.' Track qualified replies and use recurring questions in the next article.'],
            ],
        ];
    }
}
