<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Send one existing regular draft to one small, operator-bound, unsegmented audience. */
final class MailchimpCampaign implements ExecutionChannel
{
    public function prepare(Customer $business, #[\SensitiveParameter] array $binding, array $input): array
    {
        if (array_keys($input) !== ['campaign_id']) {
            throw new ExecutionBlocked('Provide only the Mailchimp draft ID.');
        }
        [$plan] = $this->preflight($business, $binding, $input['campaign_id']);

        return $plan;
    }

    public function execute(Customer $business, #[\SensitiveParameter] array $binding, array $payload): array
    {
        [$plan, $api] = $this->preflight($business, $binding, $payload['campaign_id'] ?? null);
        $current = $plan['payload'];
        ksort($current);
        ksort($payload);
        if ($payload !== $current) {
            throw new ExecutionBlocked('The draft, audience or send limit changed. Request a new preview.');
        }

        $id = $current['campaign_id'];
        $count = $current['count'];
        try {
            // This action has no conditional revision or idempotency parameter. Make exactly one attempt.
            $response = $api->send('POST', "campaigns/{$id}/actions/send");
            if (! $response->noContent()) {
                throw new RuntimeException;
            }
            $actual = $this->read($api, "campaigns/{$id}");
            $this->checkTarget($actual, $id, $current['list_id'], $count);
            $status = $actual['status'] ?? null;
            if (! in_array($status, ['sending', 'sent'], true)
                || ($actual['settings']['subject_line'] ?? null) !== $plan['preview']['Subject']
                || ! is_int($actual['emails_sent'] ?? null)
                || $actual['emails_sent'] < 0 || $actual['emails_sent'] > $count
                || ($status === 'sent' && $actual['emails_sent'] !== $count)) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new RuntimeException('Mailchimp could not confirm the send. Check the campaign and recipient activity before taking any further action.');
        }

        return [
            'reference' => $id,
            'summary' => $status === 'sent'
                ? "Mailchimp marked campaign #{$id} sent to {$count} subscribers. Delivery is unverified."
                : "Mailchimp is sending campaign #{$id} to {$count} subscribers. Check Mailchimp for completion and delivery.",
        ];
    }

    /** @return array{array, PendingRequest} */
    private function preflight(Customer $business, #[\SensitiveParameter] array $binding, mixed $id): array
    {
        $list = $binding['list_id'] ?? null;
        $limit = $binding['max_recipients'] ?? null;
        $key = $binding['api_key'] ?? null;
        if (! is_string($list) || ! preg_match('/^[A-Za-z0-9]{1,32}$/D', $list)
            || ! is_int($limit) || $limit < 1 || $limit > 500
            || ! is_string($key) || ! preg_match('/^[A-Za-z0-9]{1,240}-(us[1-9][0-9]{0,2})$/D', $key, $match)) {
            throw new ExecutionBlocked('Check the Mailchimp connection, audience and recipient limit.');
        }
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9]{1,32}$/D', $id)) {
            throw new ExecutionBlocked('Enter a Mailchimp campaign ID.');
        }

        $region = $match[1];
        $api = Http::baseUrl("https://{$region}.api.mailchimp.com/3.0")->withToken($key)
            ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
        $campaign = $this->read($api, "campaigns/{$id}");
        $count = $campaign['recipients']['recipient_count'] ?? null;
        if (! is_int($count) || $count < 1 || $count > $limit) {
            throw new ExecutionBlocked("This draft must have between 1 and {$limit} subscribed recipients.");
        }
        $this->checkTarget($campaign, $id, $list, $count);
        $settings = $campaign['settings'] ?? null;
        if (($campaign['status'] ?? null) !== 'save' || ($campaign['emails_sent'] ?? null) !== 0
            || ! empty($campaign['send_time']) || ! empty($campaign['needs_block_refresh'])
            || ! is_array($settings) || ! empty($settings['auto_tweet']) || ! empty($settings['auto_fb_post'])
            || ! empty($settings['timewarp'])) {
            throw new ExecutionBlocked('Choose a current, unsent regular email draft without scheduling or automatic social posts.');
        }

        $content = $this->read($api, "campaigns/{$id}/content");
        foreach ([$settings['subject_line'] ?? null, $settings['from_name'] ?? null, $settings['reply_to'] ?? null,
            $campaign['recipients']['list_name'] ?? null, $content['html'] ?? null] as $value) {
            if (! is_string($value) || trim($value) === '') {
                throw new ExecutionBlocked('The draft must include a subject, sender, audience name and HTML body.');
            }
        }
        if (! is_string($content['plain_text'] ?? '') || ! is_string($settings['preview_text'] ?? '')
            || ! empty($content['variate_contents'])) {
            throw new ExecutionBlocked('Only a single regular email can be reviewed.');
        }

        // HTML is untrusted source text in the preview. Never render it or fetch its remote assets.
        $preview = [
            'Mailchimp campaign' => '#'.$id,
            'Audience' => $campaign['recipients']['list_name'].' (#'.$list.')',
            'Recipients' => "All {$count} subscribed contacts. SiteToSpend checks the limit of {$limit} immediately before sending.",
            'From' => $settings['from_name'],
            'Reply to' => $settings['reply_to'],
            'Subject' => $settings['subject_line'],
            'Preview text' => $settings['preview_text'] ?? '',
            'Plain text' => $content['plain_text'] ?? '',
            'HTML source' => $content['html'],
            'Effect' => 'Send immediately. This cannot be undone. Check the rendered email in Mailchimp, including merge tags and links.',
            'Send limit' => 'Mailchimp can include changes made after the final check. Approve only if the draft and audience will stay unchanged until Mailchimp confirms the send.',
        ];
        if (strlen(json_encode($preview, JSON_THROW_ON_ERROR)) >= 120000) {
            throw new ExecutionBlocked('This email is too large to review in full. Use a smaller draft.');
        }
        $checklist = $this->read($api, "campaigns/{$id}/send-checklist");
        if (($checklist['is_ready'] ?? null) !== true) {
            throw new ExecutionBlocked('Resolve the draft’s send checklist in Mailchimp before requesting a preview.');
        }

        // Check the exact membership last. A count alone misses same-size recipient substitutions.
        $audience = $this->subscribers($api, $list, $limit, $count);
        $snapshot = hash('sha256', json_encode([
            $business->getKey(), $region, $id, $list, $limit, $campaign['recipients'], $settings,
            $campaign['tracking'] ?? null, $content['html'], $content['plain_text'] ?? null, $audience,
        ], JSON_THROW_ON_ERROR));
        $payload = ['campaign_id' => $id, 'list_id' => $list, 'count' => $count, 'snapshot' => $snapshot];

        return [compact('preview', 'payload'), $api];
    }

    private function checkTarget(array $campaign, string $id, string $list, int $count): void
    {
        $recipients = $campaign['recipients'] ?? null;
        if (($campaign['id'] ?? null) !== $id || ($campaign['type'] ?? null) !== 'regular'
            || ! is_array($recipients) || ($recipients['list_id'] ?? null) !== $list
            || ($recipients['recipient_count'] ?? null) !== $count
            || ($recipients['list_is_active'] ?? true) !== true
            || ! in_array($recipients['segment_opts'] ?? null, [null, []], true)
            || ! in_array($recipients['segment_text'] ?? null, [null, ''], true)) {
            throw new ExecutionBlocked('Choose a regular campaign addressed to the entire connected audience without segments.');
        }
    }

    private function subscribers(#[\SensitiveParameter] PendingRequest $api, string $list, int $limit, int $count): array
    {
        $data = $this->read($api, "lists/{$list}/members", [
            'status' => 'subscribed', 'count' => $limit,
            'fields' => 'list_id,total_items,members.list_id,members.id,members.status,members.last_changed',
        ]);
        if (($data['list_id'] ?? null) !== $list || ($data['total_items'] ?? null) !== $count
            || ! is_array($data['members'] ?? null) || count($data['members']) !== $count) {
            throw new ExecutionBlocked('The draft count does not match the complete subscribed audience.');
        }
        $members = [];
        foreach ($data['members'] as $member) {
            $id = $member['id'] ?? null;
            $changed = $member['last_changed'] ?? null;
            if (! is_string($id) || ! preg_match('/^[a-f0-9]{32}$/Di', $id) || isset($members[strtolower($id)])
                || ($member['status'] ?? null) !== 'subscribed' || ($member['list_id'] ?? null) !== $list
                || ! is_string($changed) || $changed === '') {
                throw new ExecutionBlocked('Could not confirm a unique set of subscribed contacts.');
            }
            $members[strtolower($id)] = $changed;
        }
        ksort($members);

        return $members;
    }

    private function read(#[\SensitiveParameter] PendingRequest $api, string $path, array $query = []): array
    {
        try {
            $response = $api->get($path, $query);
            if ($response->ok() && is_array($response->json())) {
                return $response->json();
            }
        } catch (Throwable) {
            // Do not propagate HTTP errors, tokens or any subscriber data from the response.
        }
        throw new ExecutionBlocked('Could not read the Mailchimp draft or audience. Check the connection and campaign ID.');
    }
}
