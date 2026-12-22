<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\GTM\GTMContainerService;
use App\Services\GTM\ManagedGtmBinding;
use App\Services\GTM\ReviewedGtmSession;

/** The only proposed mutation is pausing one redundant static GA4 event tag. */
class ManagedTags
{
    public function __construct(private readonly GTMContainerService $gtm, private readonly ManagedGtmBinding $bindings) {}

    /** Never create a draft while inspecting. Never expose raw GTM definitions to the portal. */
    public function inspect(AgentHire $hire): array
    {
        $checks = ['gtm_access'];
        $issues = [];
        $proposal = null;
        try {
            $session = $this->gtm->reviewSession($this->bindings->path($hire), 24);
            $live = $session->live($hire->settings['container_id'], $this->host($hire));
            $version = $live['containerVersionId'];
            $draft = $session->latestId() !== $version;
        } catch (WorkUnavailable $e) {
            $version = 'Unknown';
            $issues[] = [
                'code' => 'gtm_access', 'severity' => 'warning', 'title' => 'Managed container unverified',
                'detail' => $e->getMessage(), 'recommendation' => 'Verify the platform account and business binding, then run a fresh check.',
            ];

            return compact('checks', 'issues', 'version', 'proposal');
        }

        $checks[] = 'gtm_version';
        if ($draft) {
            $issues[] = [
                'code' => 'gtm_version', 'severity' => 'warning', 'title' => 'Unpublished GTM version',
                'detail' => 'The latest GTM version differs from published version '.$version.'.',
                'recommendation' => 'Review pending work with the container owner before proposing any change.',
            ];
        }
        $event = $hire->settings['event_name'] ?? '';
        if ($event !== '') {
            $tags = $this->matchingTags($live, $hire->settings);
            $active = array_filter($tags, fn ($tag) => ! ($tag['paused'] ?? false));
            $checks[] = 'gtm_event';
            if (! $active) {
                $issues[] = [
                    'code' => 'gtm_event', 'severity' => 'warning', 'title' => 'No direct GA4 event tag verified',
                    'detail' => 'No active tag explicitly names the approved event and destination. A variable or custom implementation may supply them.',
                    'recommendation' => 'Check the runtime test and the GTM configuration before adding another tag.',
                ];
            } else {
                $checks[] = 'gtm_duplicate';
            }
            if (count($active) > 1) {
                $pair = $this->pair($live, $tags, false);
                if ($pair && ! $draft && Customer::whereKey($hire->customer_id)->where('advertising_enabled', false)->exists()) {
                    $proposal = $this->proposal($hire, $live, $pair, false);
                }
                $issues[] = [
                    'code' => 'gtm_duplicate', 'severity' => 'warning', 'title' => 'Several active GA4 event tags',
                    'detail' => count($active).' active tags target '.$event.' on '.$hire->settings['destination'].'. Check actual sends in the browser test.',
                    'recommendation' => $proposal
                        ? 'Review the proposed pause of the identical tag. Verify one permitted event after publication.'
                        : 'Review the individual triggers and settings with the container owner. No automatic change is proposed.',
                ];
            }
        }

        return compact('checks', 'issues', 'version', 'proposal');
    }

    /**
     * The worker holds the container lock and provides a fresh approval check.
     * Recompute every field from live state. No proposed value is sent as an API payload.
     */
    public function apply(AgentHire $hire, array $proposal, callable $authorize): array
    {
        $path = $this->bindings->path($hire, true);
        $check = function () use ($authorize, $hire, $path) {
            if ($authorize() === false || $this->bindings->path($hire, true) !== $path) {
                throw new WorkUnavailable('gtm_access', 'The approved container or permission is no longer available.');
            }
        };
        $check();
        $session = $this->gtm->reviewSession($path, 63);
        $host = $this->host($hire);
        $live = $session->live($hire->settings['container_id'], $host);
        $restore = ($proposal['kind'] ?? null) === 'restore_duplicate';
        $pair = $this->pair($live, $this->matchingTags($live, $hire->settings), $restore);
        if (! $pair || ! hash_equals(ReviewedGtmSession::canonical($this->proposal($hire, $live, $pair, $restore)),
            ReviewedGtmSession::canonical($proposal))) {
            throw new WorkUnavailable('gtm_conflict', 'The reviewed change no longer matches the published container. Request a fresh inspection.');
        }
        $after = $session->setPaused($live, $pair[1], ! $restore, $host, $check);

        return [
            'version' => $after['containerVersionId'],
            'summary' => 'Tag '.$pair[1]['tagId'].($restore ? ' was restored' : ' was paused').' and the published version was verified. Recheck event delivery on the website.',
            'proposal' => $restore ? null : $this->proposal($hire, $after, $pair, true),
        ];
    }

    private function host(AgentHire $hire): string
    {
        return strtolower((string) parse_url($hire->settings['url'], PHP_URL_HOST));
    }

    private function matchingTags(array $live, array $settings): array
    {
        $tags = [];
        foreach ($live['tag'] ?? [] as $tag) {
            if (($tag['type'] ?? null) !== 'gaawe' || ($settings['event_name'] ?? '') === '') {
                continue;
            }
            $config = array_column($tag['parameter'] ?? [], 'value', 'key');
            if (($config['eventName'] ?? null) === $settings['event_name']
                && ($config['measurementIdOverride'] ?? $config['measurementId'] ?? null) === $settings['destination']) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /** Require a unique pair identical down to consent, trigger and parameter configuration. */
    private function pair(array $live, array $tags, bool $restore): ?array
    {
        if (count($tags) !== 2) {
            return null;
        }
        $definitions = [];
        foreach ($tags as $tag) {
            if (! preg_match('/^[1-9]\d*$/D', $tag['tagId'] ?? '') || empty($tag['name'])
                || empty($tag['firingTriggerId']) || ! empty($tag['setupTag']) || ! empty($tag['teardownTag'])
                || ! empty($tag['liveOnly']) || ! empty($tag['scheduleStartMs']) || ! empty($tag['scheduleEndMs'])) {
                return null;
            }
            $keys = array_column($tag['parameter'], 'key');
            if (count($keys) !== count(array_unique($keys))
                || count(array_intersect($keys, ['measurementIdOverride', 'measurementId'])) !== 1) {
                return null;
            }
            $definition = ReviewedGtmSession::entity($tag);
            unset($definition['name'], $definition['tagId'], $definition['paused']);
            $definitions[] = ReviewedGtmSession::canonical($definition);
        }
        if ($definitions[0] !== $definitions[1] || $tags[0]['tagId'] === $tags[1]['tagId']) {
            return null;
        }
        if ($this->referencesPair($live, array_column($tags, 'name'))) {
            return null;
        }
        usort($tags, static fn ($a, $b) => strnatcmp($a['tagId'], $b['tagId']));
        if (($tags[0]['paused'] ?? false) !== false || ($tags[1]['paused'] ?? false) !== $restore) {
            return null;
        }

        return $tags;
    }

    /** A tag can be part of a sequence or referenced by a nested template parameter. */
    private function referencesPair(array $entity, array $names): bool
    {
        if (in_array($entity['tagName'] ?? null, $names, true)
            || (($entity['type'] ?? null) === 'tagReference' && in_array($entity['value'] ?? null, $names, true))) {
            return true;
        }

        foreach ($entity as $field) {
            if (is_array($field) && $this->referencesPair($field, $names)) {
                return true;
            }
        }

        return false;
    }

    private function proposal(AgentHire $hire, array $live, array $pair, bool $restore): array
    {
        $target = $pair[1]['tagId'];
        $keep = $pair[0]['tagId'];
        $settings = $hire->settings;
        $change = [
            'kind' => $restore ? 'restore_duplicate' : 'pause_duplicate',
            'container_id' => $settings['container_id'], 'version' => $live['containerVersionId'],
            'event_name' => $settings['event_name'], 'destination' => $settings['destination'],
            'tag_id' => $target, 'keep_id' => $keep,
            'title' => ($restore ? 'Restore' : 'Pause').' GA4 event tag '.$target,
            'detail' => "Tags {$keep} and {$target} have identical settings for {$settings['event_name']} on {$settings['destination']}. Tag {$keep} stays active. This change applies across the container.",
            'before' => 'Tag '.$target.($restore ? ' paused' : ' active'),
            'after' => 'Tag '.$target.($restore ? ' active' : ' paused'),
            'risk' => $restore ? 'Restoring this tag may record the event twice.' : 'This proposal is based on the published configuration. Duplicate sends may be unverified. Check a controlled completion before and after the change. Event counts may drop.',
            'recovery' => $restore ? 'Run a new inspection before proposing another pause.' : 'A separate approval can restore this tag while the verified version remains live.',
        ];
        // An undo is only issued after readback. It cannot be constructed from
        // a pre-existing manually paused tag, or reused for a later version.
        $change['digest'] = hash_hmac('sha256', ReviewedGtmSession::canonical([
            $hire->customer_id, $hire->uuid, $hire->scope_version, $change, $live,
        ]), config('app.key'));

        return $change;
    }
}
