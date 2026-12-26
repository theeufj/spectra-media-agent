<?php

namespace App\Services\AgentWork\Outcomes;

/** A reviewable suggestion, never an instruction to a platform or a permission. */
final readonly class Proposal
{
    public function __construct(
        public string $key,
        public string $title,
        public string $evidence,
        public string $action,
        public string $impact,
        public string $confidence,
        public int $priority,
        public ?string $metric = null,
        public ?string $direction = null,
        public string $effort = 'medium',
    ) {}

    /** Only compare unambiguous counts, percentages or scores. Never parse money or IDs. */
    public static function number(mixed $value): ?float
    {
        if (! is_scalar($value) || is_bool($value)
            || ! preg_match('~^([0-9]{1,12}|[0-9]{1,3}(?:,[0-9]{3}){1,3})(\\.[0-9]{1,8})?(%|/100)?$~D', (string) $value, $matches)) {
            return null;
        }

        return (float) (str_replace(',', '', $matches[1]).($matches[2] ?? ''));
    }

    public static function metrics(array $report): array
    {
        $values = [];
        foreach ($report['metrics'] ?? [] as $row) {
            $label = $row['label'] ?? null;
            if (is_string($label)) {
                // Never select one of several values with the same label.
                $values[$label] = array_key_exists($label, $values) ? null : ($row['value'] ?? null);
            }
        }

        return $values;
    }
}
