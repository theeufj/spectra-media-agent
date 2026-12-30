<?php

namespace App\Services\AgentWork\Execution;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class Destinations
{
    public const SOCIAL = ['instagram', 'facebook', 'google_business_profile'];

    public const CHANNELS = [
        'instagram' => ['agent' => 'ad_creative_producer', 'name' => 'Instagram', 'class' => InstagramPost::class],
        'google_business_profile' => ['agent' => 'seo_auditor', 'name' => 'Google Business Profile', 'class' => BusinessProfilePost::class],
        'google_ads' => ['agent' => 'paid_media_manager', 'name' => 'Google Ads campaign', 'class' => GoogleCampaign::class],
        'google_search' => ['agent' => 'paid_media_manager', 'name' => 'New Google Search campaign', 'class' => GoogleSearchLaunch::class],
        'hubspot' => ['agent' => 'crm_lifecycle_manager', 'name' => 'HubSpot deal follow-up', 'class' => HubSpotDeal::class],
        'mailchimp' => ['agent' => 'ad_creative_producer', 'name' => 'Mailchimp email', 'class' => MailchimpCampaign::class],
        'facebook' => ['agent' => 'ad_creative_producer', 'name' => 'Facebook Page post', 'class' => FacebookPagePost::class],
        'wordpress' => ['agent' => 'seo_auditor', 'name' => 'WordPress page', 'class' => WordPressPage::class],
    ];

    public function adapter(string $channel): ExecutionChannel
    {
        return app(self::CHANNELS[$channel]['class']);
    }

    public function options(Customer $business, bool $includeContent = false, ?string $role = null): array
    {
        $list = [];
        foreach (MarketingDestination::forCustomer($business)->whereNotNull('binding')->get() as $destination) {
            if (! $includeContent && in_array($destination->channel, ['instagram', 'google_business_profile'], true)) {
                continue;
            }
            if (($hire = $this->hire($business, $destination)) && (! $role || $role === $hire->role)) {
                $list[$destination->channel] = self::CHANNELS[$destination->channel]['name'];
            }
        }

        return $list;
    }

    private function role(string $channel, ?array $binding): ?string
    {
        return $channel === 'mailchimp' && isset($binding['series']) ? 'crm_lifecycle_manager' : (self::CHANNELS[$channel]['agent'] ?? null);
    }

    public function hire(Customer $business, MarketingDestination $destination): ?AgentHire
    {
        $role = $this->role($destination->channel, $destination->binding);
        if (! $role || $destination->customer_id !== $business->id || ! $destination->target || ! $destination->binding) {
            return null;
        }

        $binding = $destination->binding;
        unset($binding['authorized_by']);
        try {
            if (! hash_equals($destination->target, $this->target($destination->channel, $binding))) {
                return null;
            }
        } catch (ValidationException) {
            return null;
        }
        if (isset($destination->binding['authorized_by'])) {
            $owner = User::find($destination->binding['authorized_by']);
            if (! $owner || $owner->banned_at || ! $owner->hasVerifiedEmail() || ! $owner->isOwnerOf($business)) {
                return null;
            }
        }

        return $business->agentHires()->where('status', 'active')->where('role', $role)
            ->where('operator_managed', true)->find($destination->agent_hire_id);
    }

    /** Bind a verified operator destination or an explicit owner selection from the provider picker. */
    public function bind(Customer $business, string $channel, #[\SensitiveParameter] ?array $binding, ?User $owner = null): void
    {
        if ($binding && $channel === 'wordpress' && (! is_int($binding['page_id'] ?? null) || ! is_string($binding['host'] ?? null)
            || parse_url((string) $business->website, PHP_URL_SCHEME) !== 'https'
            || strcasecmp($binding['host'], (string) parse_url((string) $business->website, PHP_URL_HOST)) !== 0)) {
            throw new ExecutionBlocked('Check the website and page.');
        }
        if ($binding && $channel === 'mailchimp' && ! is_int($binding['max_recipients'] ?? null)) {
            throw new ExecutionBlocked('Check the audience limit.');
        }
        if ($binding && $channel === 'mailchimp' && isset($binding['series'])) {
            app(MailchimpCampaign::class)->validateSeries($binding);
        }
        $target = $binding === null ? null : $this->target($channel, $binding);
        if ($owner && $binding) {
            if (! in_array($channel, self::SOCIAL, true) || ($channel !== 'google_business_profile' && ! isset($binding['page_token']))) {
                throw new ExecutionBlocked('Reconnect this publishing channel.');
            }
            $binding['authorized_by'] = $owner->id;
        }
        DB::transaction(function () use ($business, $channel, $binding, $target) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $destination = MarketingDestination::forCustomer($business)->where('channel', $channel)->lockForUpdate()->first();
            if (! $binding && ! $destination) {
                return;
            }
            if ($destination) {
                $jobs = MarketingExecution::forCustomer($business)->where('marketing_destination_id', $destination->id);
                if ((clone $jobs)->whereIn('status', ['running', 'unconfirmed'])->exists()) {
                    if ($binding) {
                        throw new ExecutionBlocked('Reconcile the last attempt before rebinding.');
                    }
                    // Revocation clears credentials immediately. Keep the destination reserved until the outcome is known.
                    $target = $destination->target;
                }
                (clone $jobs)->whereIn('status', ['review', 'queued', 'scheduled'])->update(['status' => 'cancelled', 'finished_at' => now(), 'payload' => null]);
            }
            if ($binding) {
                if (! $business->agent_invite_only || $business->is_sandbox || $business->hasAdvertising()) {
                    throw new ExecutionBlocked('Choose an agent workspace.');
                }
                $hire = $business->agentHires()->where('status', 'active')->where('operator_managed', true)
                    ->where('role', $this->role($channel, $binding))->sole();
            }
            $destination ??= new MarketingDestination(['customer_id' => $business->id, 'channel' => $channel, 'revision' => 0]);
            $destination->binding = $binding;
            $destination->target = $target;
            $destination->revision++;
            if (isset($hire)) {
                $destination->agent_hire_id = $hire->id;
            }
            $destination->save();
        });
    }

    private function target(string $channel, array $binding): string
    {
        $id = ['required', 'string', 'regex:/^[1-9][0-9]{0,24}$/D'];
        $fields = match ($channel) {
            'google_ads' => ['customer_id' => ['required', 'string', 'regex:/^\d{10}$/D'], 'campaign_id' => ['required', 'string', 'regex:/^[1-9]\d{0,18}$/D'], 'currency' => 'required|string|regex:/^[A-Z]{3}$/D',
                'budget_limit' => ['required_with:binding.bid_limit', 'string', PaidLimits::AMOUNT],
                'ad_group_id' => ['required_with:binding.bid_limit', 'string', 'regex:/^[1-9]\d{0,17}$/D'],
                'bid_limit' => ['required_with:binding.ad_group_id', 'string', PaidLimits::AMOUNT]],
            'google_search' => ['customer_id' => ['required', 'string', 'regex:/^[1-9]\d{9}$/D'], 'currency' => 'required|string|regex:/^[A-Z]{3}$/D',
                'location_id' => ['required', 'string', 'regex:/^[1-9]\d{0,9}$/D'],
                'budget_limit' => ['required', 'string', PaidLimits::AMOUNT], 'bid_limit' => ['required', 'string', PaidLimits::AMOUNT]],
            'hubspot' => ['portal_id' => $id, 'owner_id' => $id, 'pipeline_id' => 'required|string|alpha_dash:ascii|max:64', 'token' => 'required|string|max:512'],
            'facebook' => ['page_id' => $id, 'page_token' => 'sometimes|required|string|max:4096'],
            'instagram' => ['page_id' => $id, 'instagram_id' => $id, 'page_token' => 'sometimes|required|string|max:4096'],
            'google_business_profile' => ['account_id' => $id, 'location_id' => $id, 'refresh_token' => 'required|string|max:4096'],
            'wordpress' => ['page_id' => 'required|integer|min:1', 'host' => 'required|string|max:253', 'username' => 'required|string|max:150', 'application_password' => 'required|string|max:256', 'allow_landing' => 'sometimes|accepted'],
            'mailchimp' => ['list_id' => 'required|string|alpha_num:ascii|max:32', 'api_key' => 'required|string|max:256', 'max_recipients' => 'required|integer|min:1|max:500',
                'series' => ['sometimes', 'required', 'array', 'list', 'min:2', 'max:5']],
            default => throw new ExecutionBlocked('Unknown channel.'),
        };
        Validator::make(['binding' => $binding], ['binding' => ['required', 'array:'.implode(',', array_keys($fields))], ...collect($fields)->mapWithKeys(fn ($v, $k) => ['binding.'.$k => $v])->all()])->validate();
        $key = match ($channel) {
            'google_ads' => $binding['customer_id'].'/'.$binding['campaign_id'],
            'google_search' => $binding['customer_id'],
            'hubspot' => $binding['portal_id'].'/'.$binding['pipeline_id'],
            'facebook' => $binding['page_id'],
            'instagram' => $binding['instagram_id'],
            'google_business_profile' => $binding['location_id'],
            'wordpress' => strtolower($binding['host']).'/'.$binding['page_id'],
            'mailchimp' => strtolower($binding['list_id']),
        };

        return hash('sha256', $channel.'/'.$key);
    }

    public function input(string $channel, array $input): array
    {
        $id = ['required', 'string', 'regex:/^[1-9][0-9]{0,24}$/D'];
        $fields = match ($channel) {
            'google_ads' => ['status' => ['required', Rule::in(['PAUSED', 'ENABLED', 'BUDGET', 'BID'])],
                'daily_budget' => ['required_if:status,BUDGET', 'prohibited_unless:status,BUDGET', 'string', PaidLimits::AMOUNT],
                'bid' => ['required_if:status,BID', 'prohibited_unless:status,BID', 'string', PaidLimits::AMOUNT],
                'hypothesis' => 'sometimes|required|string|max:200|prohibited_unless:status,BID,BUDGET',
                'max_daily_budget' => ['required_if:status,ENABLED,BID,BUDGET', 'prohibited_if:status,PAUSED', 'string', 'max:14', 'regex:/^\d+(\.\d{1,2})?$/D']],
            'google_search' => GoogleSearchLaunch::INPUT_RULES,
            'hubspot' => ['deal_id' => $id, 'action' => ['required', Rule::in(['assign', 'follow_up'])]],
            'facebook' => ['message' => 'required|string|max:2000', 'asset_uuid' => 'sometimes|required|uuid'],
            'instagram' => ['message' => 'required|string|max:2200', 'asset_uuid' => 'required|uuid'],
            'google_business_profile' => ['message' => 'required|string|max:1500', 'asset_uuid' => 'sometimes|required|uuid', 'cta_url' => 'sometimes|required|string|url:https|max:1024'],
            'mailchimp' => ['campaign_id' => 'required|string|alpha_num:ascii|max:32'],
            'wordpress' => WordPressPage::INPUT_RULES,
            default => throw new ExecutionBlocked('Unknown channel.'),
        };
        if (array_diff_key($input, $fields) || ! $input) {
            throw new ExecutionBlocked('Supply the required fields only.');
        }

        return Validator::make($input, $fields)->validate();
    }
}
