<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Models\MarketingExecution;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** One operator-bound pipeline and owner. Never use a reporting grant for a mutation. */
final class HubSpotDeal implements ExecutionChannel
{
    private const PROPERTIES = ['pipeline', 'hubspot_owner_id', 'notes_next_activity_date', 'hs_is_closed', 'createdate'];

    private const SUBJECT = 'Review enquiry history and contact permission before following up';

    public function deals(#[\SensitiveParameter] array $binding): array
    {
        $api = $this->connection($binding);
        $base = [
            ['propertyName' => 'pipeline', 'operator' => 'EQ', 'value' => $binding['pipeline_id']],
            ['propertyName' => 'hs_is_closed', 'operator' => 'EQ', 'value' => 'false'],
        ];
        $result = $this->read($api, 'crm/v3/objects/deals/search', [
            'filterGroups' => [
                ['filters' => [...$base, ['propertyName' => 'hubspot_owner_id', 'operator' => 'NOT_HAS_PROPERTY']]],
                ['filters' => [...$base, ['propertyName' => 'hubspot_owner_id', 'operator' => 'EQ', 'value' => $binding['owner_id']],
                    ['propertyName' => 'notes_next_activity_date', 'operator' => 'NOT_HAS_PROPERTY']]],
            ],
            'sorts' => ['createdate'], 'limit' => 30, 'properties' => self::PROPERTIES,
        ], true);
        if (! is_array($result['results'] ?? null) || ! array_is_list($result['results'])) {
            throw new ExecutionBlocked('Could not check the open deals in HubSpot.');
        }
        $deals = [];
        foreach ($result['results'] as $deal) {
            if (is_array($deal) && ($action = $this->action($deal, $binding))) {
                $deals[] = ['id' => $deal['id'], 'action' => $action];
            }
        }

        return ['deals' => $deals, ...array_intersect_key($binding, array_flip(['portal_id', 'pipeline_id', 'owner_id']))];
    }

    public function prepare(Customer $business, #[\SensitiveParameter] array $binding, array $input): array
    {
        if (count($input) !== 2 || ! $this->validId($input['deal_id'] ?? null)
            || ! in_array($input['action'] ?? null, ['assign', 'follow_up'], true)) {
            throw new ExecutionBlocked('Select an eligible HubSpot deal.');
        }
        $api = $this->connection($binding);
        $id = $input['deal_id'];
        $assign = $input['action'] === 'assign';
        $snapshot = $this->snapshot($api, $business, $binding, $id, $input['action']);
        $preview = [
            'Portal' => '#'.$binding['portal_id'], 'Pipeline' => $binding['pipeline_id'], 'Deal' => '#'.$id,
            'Owner' => '#'.$binding['owner_id'], 'Change' => $assign ? 'Assign unowned deal' : 'Create internal follow-up task',
            'Effect' => 'HubSpot may trigger existing workflows and notifications. Check those first. SiteToSpend sends no email.',
        ];
        $payload = ['deal_id' => $id, 'action' => $input['action'], 'snapshot' => $snapshot];
        if (! $assign) {
            $payload['due'] = $preview['Due (UTC)'] = now('UTC')->addDay()->toIso8601ZuluString();
            $preview['Task'] = self::SUBJECT;
        }

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, #[\SensitiveParameter] array $binding, array $payload, \Closure $beforeWrite): array
    {
        $id = $payload['deal_id'] ?? null;
        $action = $payload['action'] ?? null;
        if (! $this->validId($id) || ! in_array($action, ['assign', 'follow_up'], true)) {
            throw new ExecutionBlocked('Check the HubSpot preview.');
        }
        $api = $this->connection($binding);
        $snapshot = $this->snapshot($api, $business, $binding, $id, $action);
        if (($payload['snapshot'] ?? null) !== $snapshot) {
            throw new ExecutionBlocked('The HubSpot deal changed. Preview it again.');
        }
        $owner = $binding['owner_id'];
        $properties = ['hubspot_owner_id' => $owner];
        if ($action === 'follow_up') {
            $due = $payload['due'] ?? null;
            if (! is_string($due) || $due <= now('UTC')->toIso8601ZuluString() || $due > now('UTC')->addDay()->toIso8601ZuluString()) {
                throw new ExecutionBlocked('Check the HubSpot task due date.');
            }
            $properties += ['hs_task_subject' => self::SUBJECT, 'hs_task_type' => 'TODO', 'hs_task_status' => 'NOT_STARTED', 'hs_timestamp' => $due];
        }
        $beforeWrite();
        try {
            if ($action === 'assign') {
                $write = $api->patch("crm/v3/objects/deals/{$id}", compact('properties'));
                if (! $write->ok() || $write->json('id') !== $id) {
                    throw new RuntimeException;
                }
                $actual = $this->deal($api, $id);
                if (($actual['id'] ?? null) !== $id || ($actual['archived'] ?? null) !== false
                    || ($actual['properties']['pipeline'] ?? null) !== $binding['pipeline_id']
                    || ($actual['properties']['hubspot_owner_id'] ?? null) !== $owner) {
                    throw new RuntimeException;
                }

                return ['reference' => $id, 'summary' => "HubSpot confirmed owner #{$owner} on deal #{$id}."];
            }
            $write = $api->post('crm/v3/objects/tasks', [
                'properties' => $properties,
                'associations' => [['to' => ['id' => $id], 'types' => [['associationCategory' => 'HUBSPOT_DEFINED', 'associationTypeId' => 216]]]],
            ]);
            $task = $write->json('id');
            if (! $write->created() || ! $this->validId($task)) {
                throw new RuntimeException;
            }
            $actual = $this->read($api, "crm/v3/objects/tasks/{$task}", ['properties' => implode(',', array_keys($properties)), 'associations' => 'deals']);
            $fields = $actual['properties'] ?? [];
            $links = $actual['associations']['deals'] ?? [];
            if (($actual['id'] ?? null) !== $task || ($actual['archived'] ?? null) !== false
                || ($links['results'][0]['id'] ?? null) !== $id || count($links['results']) !== 1 || ! empty($links['paging'])
                || ! is_string($fields['hs_timestamp'] ?? null)
                || CarbonImmutable::parse($fields['hs_timestamp'])->toIso8601ZuluString() !== $properties['hs_timestamp']) {
                throw new RuntimeException;
            }
            unset($properties['hs_timestamp']);
            foreach ($properties as $key => $value) {
                if (($fields[$key] ?? null) !== $value) {
                    throw new RuntimeException;
                }
            }

            return ['reference' => $task, 'summary' => "HubSpot confirmed follow-up task #{$task} on deal #{$id} for owner #{$owner}."];
        } catch (Throwable) {
            throw new RuntimeException('HubSpot could not confirm the change. Check the deal and related tasks before taking further action.');
        }
    }

    private function snapshot(#[\SensitiveParameter] PendingRequest $api, Customer $business, #[\SensitiveParameter] array $binding, string $id, string $action): string
    {
        $recent = MarketingExecution::forCustomer($business)->where('channel', 'hubspot')->whereIn('status', ['succeeded', 'confirmed_applied'])
            ->where('finished_at', '>=', now()->subDay())->select(['id', 'preview'])->lazyById();
        foreach ($recent as $item) {
            $preview = $item->preview;
            if (($preview['Portal'] ?? null) === '#'.$binding['portal_id'] && ($preview['Deal'] ?? null) === '#'.$id
                && ($preview['Change'] ?? null) === ($action === 'assign' ? 'Assign unowned deal' : 'Create internal follow-up task')) {
                throw new ExecutionBlocked('This deal already had this change in the last 24 hours. Check HubSpot.');
            }
        }
        if ($action === 'follow_up') {
            $this->checkTasks($api, $id);
        }
        $deal = $this->deal($api, $id);
        if (($deal['id'] ?? null) !== $id || $this->action($deal, $binding) !== $action
            || ! is_string($deal['updatedAt'] ?? null) || $deal['updatedAt'] === '') {
            throw new ExecutionBlocked('Choose an open deal in this pipeline that is unassigned or has no next activity with the selected owner.');
        }

        return hash('sha256', json_encode([$business->getKey(), $binding['portal_id'], $binding['pipeline_id'], $binding['owner_id'],
            $id, $deal['updatedAt'], $action, self::SUBJECT], JSON_THROW_ON_ERROR));
    }

    private function action(array $deal, #[\SensitiveParameter] array $binding): ?string
    {
        $fields = $deal['properties'] ?? [];
        if (! $this->validId($deal['id'] ?? null) || ($deal['archived'] ?? null) !== false
            || ($fields['pipeline'] ?? null) !== $binding['pipeline_id'] || ($fields['hs_is_closed'] ?? null) !== 'false'
            || ! array_key_exists('hubspot_owner_id', $fields)) {
            return null;
        }
        if (in_array($fields['hubspot_owner_id'], [null, ''], true)) {
            return 'assign';
        }

        return $fields['hubspot_owner_id'] === $binding['owner_id'] && array_key_exists('notes_next_activity_date', $fields)
            && in_array($fields['notes_next_activity_date'], [null, ''], true) ? 'follow_up' : null;
    }

    /** A missing activity date alone cannot rule out an overdue task. */
    private function checkTasks(#[\SensitiveParameter] PendingRequest $api, string $id): void
    {
        $linked = $this->read($api, "crm/v4/objects/deals/{$id}/associations/tasks", ['limit' => 100]);
        $rows = $linked['results'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 100 || ! empty($linked['paging'])) {
            throw new ExecutionBlocked('HubSpot could not confirm the full task history. Review it in HubSpot.');
        }
        if (! $rows) {
            return;
        }
        $tasks = [];
        foreach ($rows as $row) {
            $task = (string) ($row['toObjectId'] ?? '');
            if (! $this->validId($task) || isset($tasks[$task])) {
                throw new ExecutionBlocked('Check the associated tasks in HubSpot.');
            }
            $tasks[$task] = ['id' => $task];
        }
        $details = $this->read($api, 'crm/v3/objects/tasks/batch/read', ['properties' => ['hs_task_status'], 'inputs' => array_values($tasks)], true);
        if (($details['status'] ?? null) !== 'COMPLETE' || ! is_array($details['results'] ?? null) || ! empty($details['errors'])) {
            throw new ExecutionBlocked('Check the associated tasks in HubSpot.');
        }
        foreach ($details['results'] as $result) {
            if (! isset($tasks[$result['id'] ?? '']) || ($result['archived'] ?? null) !== false || ($result['properties']['hs_task_status'] ?? null) !== 'COMPLETED') {
                throw new ExecutionBlocked('A task is open or unavailable. Review existing tasks in HubSpot first.');
            }
            unset($tasks[$result['id']]);
        }
        if ($tasks) {
            throw new ExecutionBlocked('HubSpot could not confirm all associated tasks.');
        }
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,24}$/D', $id) === 1;
    }

    private function deal(#[\SensitiveParameter] PendingRequest $api, string $id): array
    {
        return $this->read($api, "crm/v3/objects/deals/{$id}", ['properties' => implode(',', self::PROPERTIES)]);
    }

    private function connection(#[\SensitiveParameter] array $binding): PendingRequest
    {
        $api = Http::baseUrl('https://api.hubapi.com')->acceptJson()->withToken($binding['token'])
            ->withoutRedirecting()->connectTimeout(2)->timeout(4);
        $portal = $this->read($api, 'account-info/v3/details');
        if ((string) ($portal['portalId'] ?? '') !== $binding['portal_id']) {
            throw new ExecutionBlocked('This token does not match the selected HubSpot account.');
        }
        $owner = $this->read($api, 'crm/v3/owners/'.$binding['owner_id']);
        if (($owner['id'] ?? null) !== $binding['owner_id'] || ($owner['archived'] ?? null) !== false || empty($owner['userId'])) {
            throw new ExecutionBlocked('Select an active HubSpot owner.');
        }

        return $api;
    }

    private function read(#[\SensitiveParameter] PendingRequest $api, string $path, array $data = [], bool $post = false): array
    {
        try {
            $response = $post ? $api->post($path, $data) : $api->get($path, $data);
            if ($response->ok() && is_array($response->json())) {
                return $response->json();
            }
        } catch (Throwable) {
            // Never surface provider response text, tokens or customer details.
        }
        throw new ExecutionBlocked('Could not verify HubSpot data. Check the private app permissions and try again later.');
    }
}
