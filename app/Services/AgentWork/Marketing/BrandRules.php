<?php

namespace App\Services\AgentWork\Marketing;

use Normalizer;

/** Apply the owner's literal phrases to the actual copy, never to the brief or evidence around it. */
final class BrandRules
{
    public static function valid(array $automation): bool
    {
        return self::terms($automation) !== null;
    }

    public static function allows(string $copy, array $automation): bool
    {
        $rules = self::terms($automation);
        if (! $rules) {
            return false;
        }
        $text = self::normalise($copy);
        if ($text === '' || array_any($rules['blocked_terms'], fn ($term) => str_contains($text, $term))) {
            return false;
        }
        foreach ($rules['required_terms'] as $term) {
            // Requiring "free" must not be satisfied by "freedom". Punctuation stays literal.
            $start = preg_match('/^[\pL\pN]/u', $term) ? '(?<![\pL\pN])' : '';
            $end = preg_match('/[\pL\pN]$/u', $term) ? '(?![\pL\pN])' : '';
            if (preg_match('/'.$start.preg_quote($term, '/').$end.'/u', $text) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function terms(array $automation): ?array
    {
        $rules = ['blocked_terms' => [], 'required_terms' => []];
        foreach (array_keys($rules) as $key) {
            if (! array_key_exists($key, $automation)) {
                continue;
            }
            $list = $automation[$key];
            if (! is_array($list) || ! array_is_list($list)) {
                return null;
            }
            foreach ($list as $value) {
                $term = is_string($value) ? self::normalise($value) : '';
                if ($term === '') {
                    return null;
                }
                $rules[$key][] = $term;
            }
        }
        foreach ($rules['required_terms'] as $term) {
            if (array_any($rules['blocked_terms'], fn ($blocked) => str_contains($term, $blocked))) {
                return null;
            }
        }

        return $rules;
    }

    private static function normalise(string $value): string
    {
        // Strip invisible formatting before compatibility normalization and Unicode case folding.
        $plain = preg_replace('/\p{Cf}+/u', '', $value);
        $text = $plain === null ? false : Normalizer::normalize($plain, Normalizer::FORM_KC);
        if ($text === false) {
            return '';
        }

        return trim(preg_replace('/[\s\pZ]+/u', ' ', mb_convert_case($text, MB_CASE_FOLD, 'UTF-8')) ?? '');
    }
}
