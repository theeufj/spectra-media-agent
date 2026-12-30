<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use Illuminate\Support\Str;

/** Append one plain-text invitation and same-site link. The existing page body never enters history. */
final class WordPressLanding
{
    private const LIMITS = ['landing_copy' => 1000, 'cta_label' => 80, 'cta_path' => 240, 'experiment_goal' => 240];

    public static function validate(#[\SensitiveParameter] array $binding, array $input): array
    {
        if (($binding['allow_landing'] ?? null) !== true) {
            throw new ExecutionBlocked('Only title and excerpt edits are enabled for this page.');
        }
        if (array_keys($input) === ['restore_uuid'] && is_string($input['restore_uuid']) && Str::isUuid($input['restore_uuid'])) {
            return $input;
        }
        if (array_diff_key($input, self::LIMITS) || array_diff_key(self::LIMITS, $input)) {
            throw new ExecutionBlocked('Supply the landing copy, link text, page path and experiment goal together, separately from other edits.');
        }
        $changes = [];
        foreach (self::LIMITS as $key => $limit) {
            $text = $input[$key];
            if (! is_string($text) || trim($text) === '' || mb_strlen($text) > $limit || ! mb_check_encoding($text, 'UTF-8')
                || preg_match('/[<>\[\]\p{C}]/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== 0) {
                throw new ExecutionBlocked('Use single-line plain text without HTML or shortcodes for the landing section and goal.');
            }
            $changes[$key] = trim($text);
        }
        if (! preg_match('~^/(?!wp-|xmlrpc)(?:[a-z0-9_-]+/)*[a-z0-9_-]*$~iD', $changes['cta_path'])) {
            throw new ExecutionBlocked('Choose a public path on this website, such as /contact, without a domain or query string.');
        }

        return $changes;
    }

    public static function plan(Customer $business, array $target, array $page, array $changes): array
    {
        if (isset($changes['restore_uuid'])) {
            return self::restore($business, $target, $page, $changes['restore_uuid']);
        }
        $body = $page['content'];
        // A body write resubmits the original markup. Limit it to simple, balanced content
        // so shortcodes, embedded forms or a page builder cannot swallow the new section.
        $plain = preg_replace('~<!-- /?wp:(?:paragraph|heading|list|list-item) -->~', '', $body);
        if (strlen($body) > 65536 || trim($body) !== $body || $plain === null
            || preg_match('~\[|\]|<(?!(?:/?(?:p|strong|em|ul|ol|li|h[1-6]|b|i)|br ?/|/a|a href="https://[^"<>]+")>)~i', $plain)
            || ! (new \DOMDocument)->loadXML('<root>'.str_replace('&', '&amp;', $plain).'</root>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new ExecutionBlocked('This page needs manual editing in WordPress. Select a simple page with plain paragraphs, headings or lists.');
        }
        $url = 'https://'.$target['host'].$changes['cta_path'];
        $copy = '<p>'.e($changes['landing_copy']).'</p>';
        $link = '<p><a href="'.$url.'">'.e($changes['cta_label']).'</a></p>';
        if (str_contains($body, $copy) || str_contains($body, $link)) {
            throw new ExecutionBlocked('This page already contains the proposed copy or link.');
        }
        $block = static fn ($html) => str_contains($body, '<!-- wp:')
            ? "<!-- wp:paragraph -->\n{$html}\n<!-- /wp:paragraph -->" : $html;
        $suffix = ($body === '' ? '' : "\n\n").$block($copy)."\n\n".$block($link);
        $page['content'] .= $suffix;

        return ['body' => $page['content'], 'preview' => [
            'Experiment goal' => $changes['experiment_goal'],
            'New paragraph' => $changes['landing_copy'],
            'Link text' => $changes['cta_label'],
            'Link destination' => $url,
            'Append to page' => $suffix,
            'Reviewed page fingerprint' => self::fingerprint($page),
            'Effect' => 'Publishes these two paragraphs at the end of the existing page immediately. Check the live link and layout.',
            'Measurement' => 'Compare site-wide GA4 funnel completion in Conversion Manager reports before and after publication. This is observational.',
            'Undo' => 'Preview removal of just this section, then approve separately. Later edits require manual review.',
        ]];
    }

    private static function restore(Customer $business, array $target, array $page, string $uuid): array
    {
        $bound = MarketingDestination::forCustomer($business)->where('channel', 'wordpress')->first();
        $original = $bound ? MarketingExecution::forCustomer($business)
            ->where('channel', 'wordpress')->where('uuid', $uuid)->where('status', 'succeeded')
            ->where('marketing_destination_id', $bound->id)->where('revision', $bound->revision)
            ->where('agent_hire_id', $bound->agent_hire_id)->whereNotNull('approved_at')->first() : null;
        $suffix = $original?->preview['Append to page'] ?? null;
        if (! is_string($suffix) || $suffix === '' || ! str_ends_with($page['content'], $suffix)
            || ($original->preview['Reviewed page fingerprint'] ?? null) !== self::fingerprint($page)
            || ($original->receipt['reference'] ?? null) !== 'WordPress page #'.$target['page_id'].' · '.$page['modified_gmt'].' UTC') {
            throw new ExecutionBlocked('The page or connection changed. Check its revision history in WordPress before restoring.');
        }

        return ['body' => substr($page['content'], 0, -strlen($suffix)), 'preview' => [
            'Restore change' => $uuid,
            'Remove from page' => $suffix,
            'Effect' => 'Immediately removes only this section and restores the previous page body. Check the live page and its cache.',
        ]];
    }

    private static function fingerprint(array $page): string
    {
        unset($page['modified_gmt']);

        return hash('sha256', json_encode($page, JSON_THROW_ON_ERROR));
    }
}
