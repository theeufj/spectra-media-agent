<?php

namespace App\Services\AgentWork\Knowledge;

use App\Models\AgentHire;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Str;
use Money\Currencies\ISOCurrencies;

/** Keep provider input, internal pricing checks and persisted references separate. */
final readonly class CreativeKnowledge
{
    private const TOPICS = ['profile', 'brand', 'products', 'audience', 'positioning', 'policy'];

    private const NUMBER = '/\pN+(?:[.,]\pN+)*(?:\h*%)?/u';

    public function __construct(private BusinessKnowledge $knowledge) {}

    public function forTask(AgentHire $hire, #[\SensitiveParameter] string $query, bool $image = false, bool $local = false): array
    {
        $references = $citations = [];
        $warning = $rate = null;
        if ($hire->role === 'ad_creative_producer' && ! empty($hire->settings['invited'])) {
            if (! $image && $this->prices($query)) {
                $rates = $this->knowledge->eligibleSources($hire, true, ['pricing'])->where('kind', 'rate');
                if ($rates->isNotEmpty()) {
                    $source = $this->knowledge->currentRate($rates, $query);
                    $rate = $source?->details['rate'] ?? null;
                    if (! $source || ! $rate || ! $this->matchesRate($query, $rate)) {
                        throw new WorkUnavailable('creative_rate_conflict', 'Check the offer name on the first line, the current rate and its terms. Use the currency code and exact amount with two decimals, or omit pricing.');
                    }
                    $citations[] = $source->only('uuid', 'version') + ['method' => 'exact', 'position' => null];
                }
            }
            if (! $local) {
                $context = $this->knowledge->resolve($hire, $query, false, self::TOPICS);
                $warning = $context['warning'];
                foreach ($context['results'] as $result) {
                    $references[] = ['category' => $result['category'], 'text' => $result['excerpt']];
                    $citations[] = BusinessKnowledge::citation($result);
                }
            }
        }

        return compact('references', 'citations', 'warning', 'rate');
    }

    /** Notes and document matches can guide the language, never approve a new figure. */
    public function checkFigures(array $draft, string $brief, ?array $rate): void
    {
        preg_match_all(self::NUMBER, $brief, $approved);
        $prices = $this->prices($brief);
        foreach (['headlines', 'descriptions', 'directions'] as $field) {
            foreach ($draft[$field] as $line) {
                preg_match_all(self::NUMBER, $line, $numbers);
                if (array_diff($numbers[0], $approved[0]) || array_diff($this->prices($line), $prices)
                    || ($rate && ! $this->matchesRate($line, $rate))) {
                    throw new WorkUnavailable('creative_unapproved_figure', 'A proposed figure or price did not match the approved brief and terms. Check the brief and retry.');
                }
            }
        }
    }

    private function prices(string $text): array
    {
        if (! preg_match('/\pN/u', $text)) {
            return [];
        }
        // Match supported currency codes without treating acronyms like SEO and GST as money.
        static $codes;
        $codes ??= implode('|', iterator_to_array(new ISOCurrencies));
        $currency = '(?:\p{Sc}|(?<!\pL)(?:'.$codes.'|dollars?|pounds?|euros?)(?!\pL))';
        $amount = '\pN+(?:[.,]\pN+)*';
        preg_match_all("/(?:{$currency}\h*{$amount}|{$amount}\h*{$currency})/iu", $text, $matches);

        return array_map(fn ($value) => Str::upper(Str::squish($value)), $matches[0]);
    }

    private function matchesRate(string $text, array $rate): bool
    {
        $prices = $this->prices($text);
        $terms = $rate['terms'] ?? '';

        return ! $prices || (! array_diff($prices, [$rate['currency'].' '.$rate['amount']])
            && ($terms === '' || Str::contains($text, $terms, ignoreCase: true)));
    }

    public function current(AgentHire $hire, array $citations): bool
    {
        return $this->knowledge->current($hire, $citations);
    }
}
