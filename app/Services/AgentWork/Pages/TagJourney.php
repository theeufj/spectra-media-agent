<?php

namespace App\Services\AgentWork\Pages;

use App\Services\Crawling\WebsiteRenderer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Only aggregate observations may come back from the isolated browser. */
final class TagJourney
{
    private const SCENARIOS = ['complete', 'repeat', 'abandon', 'denied'];

    public static function settings(array $input): array
    {
        $data = Validator::make($input, [
            'container_id' => ['nullable', 'string', 'max:40', 'regex:/^(GTM|GT)-[A-Z0-9]+$/iD'],
            'event_name' => ['nullable', 'required_with:destination,required_fields,value_cents', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_]{0,39}$/D'],
            'destination' => ['nullable', 'required_with:event_name', 'string', 'regex:/^G-[A-Z0-9]{1,32}$/iD'],
            'required_fields' => ['nullable', 'string', 'max:500'],
            'value_cents' => ['nullable', 'integer', 'min:0', 'max:99999999999'],
        ], [
            'destination.regex' => 'Enter a GA4 measurement ID starting with G-.',
            'event_name.regex' => 'Use an event name of up to 40 letters, numbers or underscores, starting with a letter.',
        ])->validate();

        $fields = array_map('trim', explode(',', $data['required_fields'] ?? ''));
        if ($fields === ['']) {
            $fields = [];
        }
        foreach ($fields as $field) {
            if (count($fields) > 12 || ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,39}(?:\.[a-zA-Z_][a-zA-Z0-9_]{0,39}){0,2}$/D', $field)) {
                throw ValidationException::withMessages(['required_fields' => 'Enter up to 12 comma-separated field names such as transaction_id, currency or ecommerce.value.']);
            }
        }

        return [
            'container_id' => strtoupper($data['container_id'] ?? ''),
            'event_name' => $data['event_name'] ?? '',
            'destination' => strtoupper($data['destination'] ?? ''),
            'required_fields' => implode(',', array_unique($fields)),
            'value_cents' => isset($data['value_cents']) && $data['value_cents'] !== '' ? (int) $data['value_cents'] : null,
        ];
    }

    public static function inspect(array $settings, string $url, string $requestedUrl): array
    {
        $unknown = ['issues' => [], 'checks' => [], 'runtime_tested' => false];
        if (blank($settings['event_name'] ?? null)) {
            return $unknown + ['runtime' => 'Source only. No event journey was requested.'];
        }
        $target = rtrim($settings['url'], '/');
        if ($requestedUrl !== $settings['url']
            || ($target !== rtrim($url, '/') && preg_replace('~^http://~', 'https://', $target) !== rtrim($url, '/'))) {
            return $unknown + ['runtime' => 'Source only. The event journey is limited to the approved start page.'];
        }
        try {
            $observations = app(WebsiteRenderer::class)->tagJourney($url, $settings);
        } catch (ConnectionException|\RuntimeException|\InvalidArgumentException) {
            return self::unavailable('Check the isolated renderer, approved URL and test scripts before retrying.');
        }
        if (($observations['status'] ?? '') === 'missing_hook') {
            return self::unavailable('Install the siteToSpendTagTest hook on the approved test page and repeat the check.');
        }
        if (! self::complete($observations)) {
            return self::unavailable('Check the test hook, scripts and renderer, then repeat all four scenarios.');
        }

        $checks = ['tag_runtime'];
        $issues = [];
        $check = static function (string $code, bool $failed, string $title, string $detail, string $recommendation, string $severity = 'warning') use (&$checks, &$issues) {
            $checks[] = $code;
            if ($failed) {
                $issues[] = compact('code', 'title', 'detail', 'recommendation', 'severity');
            }
        };

        $normal = $observations['complete'];
        $repeat = $observations['repeat'];
        $abandon = $observations['abandon'];
        $denied = $observations['denied'];
        $event = $settings['event_name'];
        $destination = $settings['destination'];
        $check('tag_event_count', $normal['events'] !== 1, 'Unexpected data layer event count',
            "Completion produced {$normal['events']} {$event} events. Expected one.",
            'Fire the event only from the confirmed success handler and remove any second listener.');
        $check('tag_send_count', $normal['sends'] !== 1, 'Unexpected GA4 request count',
            "Completion attempted {$normal['sends']} {$event} requests to {$destination}. Expected one.",
            'Preview the event trigger, destination and consent settings. Check for overlapping direct and container tracking.');
        $check('tag_repeat', $repeat['events'] !== 1 || $repeat['sends'] !== 1, 'Repeated submission did not produce exactly one event',
            "Repeating the same completion produced {$repeat['events']} events and {$repeat['sends']} requests to {$destination}.",
            'Deduplicate callbacks by a stable transaction or enquiry reference, then repeat the same submission.');
        // Silence is only meaningful if the same event actually fired in the
        // positive control. A broken sender must not close a prior consent issue.
        $abandoned = $abandon['events'] + $abandon['sends'] + $abandon['unexpected'] > 0;
        if ($abandoned || ($normal['events'] && $normal['sends'])) {
            $check('tag_abandon', $abandoned, 'Abandonment generated a conversion',
                "Leaving before completion produced {$abandon['events']} {$event} events and ".($abandon['sends'] + $abandon['unexpected']).' attempted requests.',
                'Trigger only on confirmation. Remove link clicks and form starts from this conversion trigger.');
        }
        $prohibited = $denied['sends'] + $denied['unexpected'] > 0;
        if ($prohibited || $normal['sends']) {
            $check('tag_consent', $prohibited, 'Event request attempted after consent denial',
                'The denied scenario attempted '.($denied['sends'] + $denied['unexpected'])." {$event} requests. The browser blocked delivery.",
                'Check consent defaults and require the relevant grant before firing this event. Retest with consent denied.', 'critical');
        }

        $unexpected = array_sum(array_column($observations, 'unexpected'));
        if ($unexpected || ($normal['sends'] && $repeat['sends'])) {
            $check('tag_destination', $unexpected > 0, 'Unexpected GA4 destination',
                "{$unexpected} intercepted {$event} requests did not target {$destination}.",
                'Check the measurement ID in each tag and remove unintended routing.', 'critical');
        }
        if ($settings['required_fields'] !== '' && $normal['events'] && $repeat['events']) {
            $check('tag_fields', $normal['missing'] || $repeat['missing'], 'Required event fields missing',
                "At least one {$event} data layer event omitted a required field. Required fields are {$settings['required_fields']}.",
                'Set every required field on the completion event before the tag fires.');
        }
        if ($settings['value_cents'] !== null && $normal['events'] && $repeat['events'] && $normal['sends'] && $repeat['sends']) {
            $check('tag_value', $normal['wrong_value'] || $repeat['wrong_value'], 'Event value mismatch',
                "The event or intercepted GA4 request omitted the expected value or differed from {$settings['value_cents']} cents.",
                'Check decimal amounts in the event and the GA4 value mapping. Convert cents to currency units only once.');
        }

        $runtime = "Synthetic {$event} test. Completion and repeat attempted {$normal['sends']} and {$repeat['sends']} GA4 requests to {$destination}. "
            .'Abandoned and denied attempts were '.($abandon['sends'] + $abandon['unexpected']).' and '.($denied['sends'] + $denied['unexpected'])
            .'. Requests were intercepted. Destination receipt remains unverified.';

        return compact('checks', 'issues', 'runtime') + ['runtime_tested' => true];
    }

    private static function unavailable(string $recommendation): array
    {
        return [
            'runtime_tested' => false,
            'runtime' => 'Unverified. '.$recommendation,
            'checks' => [],
            'issues' => [[
                'code' => 'tag_runtime', 'title' => 'Browser journey could not be verified', 'severity' => 'warning',
                'detail' => 'The browser did not complete all four checks. Previous runtime findings still need a retest.',
                'recommendation' => $recommendation,
            ]],
        ];
    }

    private static function complete(array $observations): bool
    {
        if (count($observations) !== count(self::SCENARIOS)) {
            return false;
        }
        foreach (self::SCENARIOS as $scenario) {
            $row = $observations[$scenario] ?? null;
            if (! is_array($row) || ! is_bool($row['missing'] ?? null) || ! is_bool($row['wrong_value'] ?? null)) {
                return false;
            }
            foreach (['events', 'sends', 'unexpected'] as $key) {
                if (! is_int($row[$key] ?? null) || $row[$key] < 0 || $row[$key] > 10000) {
                    return false;
                }
            }
        }

        return true;
    }
}
