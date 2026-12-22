<?php

namespace App\Services\AgentWork\Analysis;

use App\Services\AgentWork\WorkUnavailable;

/** Both agents count the latest state on the original sale date, independent of ad attribution. */
final readonly class SalesSummary
{
    private function __construct(
        public string $provider,
        public string $currency,
        public array $totals,
        public array $states,
    ) {}

    public static function from(array $sources, string $currency): self
    {
        $provider = array_find($sources, fn ($source) => $source['kind'] === 'provider');
        $states = [];
        $totals = [
            'confirmed' => 0, 'fully_refunded' => 0, 'pending' => 0, 'cancelled' => 0,
            'gross_cents' => 0, 'refunded_cents' => 0,
        ];
        foreach ($provider['days'] as $rows) {
            foreach ($rows as $row) {
                $reference = $row['reference'];
                if (isset($states[$reference])) {
                    throw new WorkUnavailable('duplicate_sale', 'The provider repeated a sale reference. Correct the source days before running again.');
                }

                $state = $row['status'];
                if ($state === 'confirmed') {
                    $amount = $row['amount_cents'];
                    $refunded = $row['refunded_cents'];
                    $totals['gross_cents'] += $amount;
                    $totals['refunded_cents'] += $refunded;
                    // A confirmed zero-value lead still counts.
                    if ($amount > 0 && $refunded === $amount) {
                        $state = 'fully_refunded';
                    }
                }
                $states[$reference] = $state;
                $totals[$state]++;
            }
        }
        $totals['net_cents'] = $totals['gross_cents'] - $totals['refunded_cents'];

        return new self($provider['name'], $currency, $totals, $states);
    }

    public function money(int $cents): string
    {
        return $this->currency.' '.PerformanceWindow::money($cents);
    }

    public function metrics(): array
    {
        return [
            ['label' => 'Confirmed sales', 'value' => number_format($this->totals['confirmed'])],
            ['label' => 'Net sales', 'value' => $this->money($this->totals['net_cents'])],
        ];
    }

    public function breakdown(): array
    {
        $totals = $this->totals;

        return [
            'title' => 'Sales recorded by '.$this->provider,
            'severity' => 'info',
            'detail' => $this->money($totals['gross_cents']).' gross less '.$this->money($totals['refunded_cents'])
                .' in refunds leaves '.$this->money($totals['net_cents']).' net. '
                ."The sales count excludes {$totals['pending']} pending, {$totals['cancelled']} cancelled and {$totals['fully_refunded']} fully refunded.",
            'recommendation' => $totals['pending'] ? 'Update the original day when pending sales settle.' : '',
        ];
    }
}
