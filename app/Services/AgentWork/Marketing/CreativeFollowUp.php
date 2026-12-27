<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AdCopyFeeScopeValidator;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\CreativeKnowledge;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Review the exact copy delivered to the owner. Never generate a replacement or submit an ad. */
final readonly class CreativeFollowUp
{
    private const CTA = '/\b(book|order|shop|buy|contact|reserve|request|enquire|quote|subscribe|sign up|get started|try|call|start|apply)\b/iu';

    private const CLAIM = '/\b(?:free|guaranteed?|unlimited|same[ -]day|monthly|annual(?:ly)?|one[ -]time|per (?:week|month|year)|no (?:contract|fees?|cost)|risk[ -]free|lowest price|instant|exclusive|money[ -]back)\b/iu';

    public function __construct(private CreativeKnowledge $knowledge, private AdCopyFeeScopeValidator $fees, private AgentTools $tools) {}

    public static function describe(string $role, string $key): ?string
    {
        if ($role !== 'ad_creative_producer') {
            return null;
        }

        return match ($key) {
            'review_draft' => 'Check draft figures, offer wording and fees against the brief and public page, and look for matching calls to action. No clicks or publishing.',
            'test_headlines' => 'Select two distinct draft headlines and prepare a controlled comparison with a success metric. No ad launch or spend.',
            default => null,
        };
    }

    public function run(AgentHire $hire, AgentWorkItem $item, string $key, array $report, array $automation = []): array
    {
        if (! self::describe($hire->role, $key) || $item->action !== 'draft' || $item->target !== ($hire->settings['url'] ?? null)) {
            throw new \InvalidArgumentException('This task needs a matching creative draft.');
        }

        $headlines = $descriptions = [];
        foreach ($report['findings'] ?? [] as $row) {
            if (! is_string($row['detail'] ?? null) || ! preg_match('/^(Headline|Description) [1-9]\d?$/D', $row['title'] ?? '', $match)) {
                continue;
            }
            $text = Str::squish($row['detail']);
            if ($text === '') {
                continue;
            }
            if ($match[1] === 'Headline') {
                $headlines[$row['title']] = $text;
            } else {
                $descriptions[$row['title']] = $text;
            }
        }

        if ($key === 'test_headlines' && ! $automation) {
            return $this->experiment($headlines);
        }
        $brief = $hire->settings['brief'] ?? null;
        if (! empty($hire->settings['invited'])) {
            // Invitations keep the actual brief in the approved grant, never in hire settings.
            $business = $hire->customer;
            $grant = $business instanceof Customer ? ($this->tools->forHire($hire, $business)['brief'] ?? null) : null;
            $brief = $grant && $grant->id === ($hire->settings['tool_ids']['brief'] ?? null)
                ? ($grant->credentials['brief'] ?? null) : null;
        }
        if (! $headlines || ($key === 'review_draft' && ! $descriptions) || ! is_string($brief) || trim($brief) === '') {
            return $this->blocked('The original copy or approved brief is incomplete.', 'Provide the brief and run a new draft.');
        }

        try {
            // Local mode checks current rate terms without embeddings or text generation.
            $rate = $this->knowledge->forTask($hire, $brief, local: true)['rate'];
            if ($key === 'test_headlines') {
                // Each arm must stand on its own. Surrounding evidence cannot supply required wording.
                $eligible = array_filter($headlines, fn ($text) => BrandRules::allows($text, $automation));
                if (count($eligible) < 2 && $eligible !== $headlines) {
                    return $this->blocked('Too few headlines meet the plan’s brand rules.', 'Review the blocked and required phrases before drafting again.');
                }
                $this->knowledge->checkFigures(['headlines' => $eligible, 'descriptions' => [], 'directions' => []], $brief, $rate);

                return $this->experiment($eligible);
            }
        } catch (WorkUnavailable) {
            return $this->blocked('The current rate and brief could not be reconciled.', 'Review the offer, price and terms before drafting again.');
        }
        $copy = $headlines + $descriptions;
        if (! BrandRules::allows(implode("\n", $copy), $automation)) {
            return $this->blocked('The draft did not meet the plan’s brand rules.', 'Review the blocked and required phrases before drafting again.');
        }
        try {
            MonitorSettings::validate(['monitor' => true, 'url' => $item->target], 'seo_auditor');
            $page = PublicPage::fetch($item->target)->readableDocument();
        } catch (ValidationException|WorkUnavailable) {
            return $this->blocked('The destination has no readable public HTML for this check.', 'Check the approved URL and review the rendered page.');
        }

        foreach ($page->filter('body [hidden], body [aria-hidden="true"]') as $hidden) {
            $hidden->parentNode?->removeChild($hidden);
        }
        $body = $page->filter('body')->text('');
        $controls = implode(' ', $page->filter('body a[href], body button, body [role="button"]')
            ->filter(':not([disabled]):not([aria-disabled="true"])')->each(fn ($node) => $node->text('')));
        $issues = [];
        foreach (['brief' => $brief, 'page' => $body] as $source => $text) {
            $gaps = [];
            foreach ($copy as $label => $line) {
                try {
                    $this->knowledge->checkFigures(['headlines' => [$line], 'descriptions' => [], 'directions' => []], $text, $rate);
                } catch (WorkUnavailable) {
                    $gaps[] = $label;

                    continue;
                }
                preg_match_all(self::CLAIM, Str::lower($line), $terms);
                if (array_any($terms[0], static fn ($term) => ! preg_match('/\b'.preg_quote($term, '/').'\b/iu', $text))) {
                    $gaps[] = $label;
                }
            }
            if ($gaps) {
                $issues[] = 'Figure, rate term or offer wording unmatched in the '.$source.' for '.implode(', ', $gaps).'.';
            }
        }
        if (! empty($rate['terms']) && ! Str::contains($body, $rate['terms'], ignoreCase: true)) {
            $issues[] = 'The current rate conditions were not found on the page.';
        }
        if (! $this->fees->validate($headlines, $descriptions, ['sources' => [['content' => $brief], ['content' => $body]]])['is_valid']) {
            $issues[] = 'A fee waiver could obscure separate media or usage charges.';
        }
        preg_match_all(self::CTA, Str::lower(implode(' ', $copy)), $requests);
        preg_match_all(self::CTA, Str::lower($controls), $buttons);
        if (! array_intersect($requests[0], $buttons[0])) {
            $issues[] = 'No matching call-to-action term was found in the page links or buttons.';
        }

        return [
            'status' => $issues ? 'needs_input' : 'completed',
            'summary' => 'Screened '.count($headlines).' headlines and '.count($descriptions).' descriptions against the brief and page source.',
            'evidence' => $issues ?: ['No unmatched figures, flagged offer terms or fee conflicts detected.', 'The copy and a page control share call-to-action wording.'],
            'next_step' => ($issues ? 'Resolve each flagged discrepancy. ' : '').'Verify claims in context and test the mobile action before approving the draft. No controls were clicked.',
        ];
    }

    private function experiment(array $headlines): array
    {
        $rules = config('platform_rules.google');
        $choices = [];
        foreach ($headlines as $label => $text) {
            if (mb_strlen($text) < $rules['headline_min_length'] || mb_strlen($text) > $rules['headline_max_length']
                || preg_match('~[<>!@#/?\[\]\p{C}]|\w\.\pL{2,}|\b(?:GTM|GT|AW|G)-[a-z0-9]{3,}|\d{7,}~iu', $text)) {
                continue;
            }
            $id = preg_replace('/[^\pL\pN]+/u', '', Str::lower($text));
            if ($id !== '') {
                $choices[$id] ??= ['label' => $label, 'text' => $text, 'cta' => (bool) preg_match(self::CTA, $text)];
            }
        }
        if (count($choices) < 2) {
            return $this->blocked('Fewer than two distinct usable headlines were found.', 'Supply two Google Search headlines in a fresh draft.');
        }
        $first = array_find($choices, fn ($line) => ! $line['cta']) ?? reset($choices);
        $second = array_find($choices, fn ($line) => $line['cta'] !== $first['cta'])
            ?? array_find($choices, fn ($line) => $line !== $first);

        return [
            'status' => 'completed',
            'summary' => 'Prepared a two-arm headline test. No ads have been launched.',
            'evidence' => [
                'A ('.$first['label'].') “'.$first['text'].'”',
                'B ('.$second['label'].') “'.$second['text'].'”',
                'Split traffic equally over the same dates. Change only this headline in the same position. Keep other copy, audience, offer, bids and page fixed.',
                'Compare confirmed outcomes divided by clicks for each arm. Report inconclusive if either arm lacks enough clicks or reliable attribution.',
            ],
            'next_step' => 'Verify both claims, define the minimum sample and test window, and obtain separate launch approval.',
        ];
    }

    private function blocked(string $summary, string $next): array
    {
        return ['status' => 'needs_input', 'summary' => $summary, 'evidence' => [], 'next_step' => $next];
    }
}
