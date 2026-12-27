<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Keep OAuth grants out of the browser, including during account selection. */
final readonly class PublishingAccess
{
    public const CHANNELS = ['meta' => ['facebook', 'instagram'], 'google' => ['google_business_profile']];

    public function __construct(private Destinations $destinations, private AgentTools $tools) {}

    public function client(string $provider): GooglePublishing|MetaPublishing
    {
        return match ($provider) {
            'meta' => app(MetaPublishing::class),
            'google' => app(GooglePublishing::class),
            default => throw new ExecutionBlocked('Unknown publishing provider.'),
        };
    }

    public function clientId(string $provider): string
    {
        return (string) config($provider === 'google' ? 'services.agent_google_business.client_id' : 'services.agent_meta_publish.client_id');
    }

    private function sessionKey(Customer $business): string
    {
        return 'publishing_picker_'.$business->id;
    }

    private function cacheKey(Request $request, Customer $business, string $id): string
    {
        return 'publishing:'.$business->id.':'.$request->user()->id.':'.$id;
    }

    public function clear(Request $request, Customer $business): void
    {
        if ($id = $request->session()->pull($this->sessionKey($business))) {
            Cache::forget($this->cacheKey($request, $business, $id));
        }
    }

    public function assignments(Customer $business, array $channels): array
    {
        $hires = $business->agentHires()->where('operator_managed', true)->where('status', 'active')->get()->keyBy('role');
        $bound = MarketingDestination::forCustomer($business)->whereIn('channel', $channels)->get()->keyBy('channel');
        $snapshot = [];
        foreach ($channels as $channel) {
            $hire = $hires->get(Destinations::CHANNELS[$channel]['agent']);
            $current = $bound->get($channel);
            if (! $hire || $current?->binding || $current?->target) {
                throw new ExecutionBlocked('The channel is connected, awaiting verification or missing its active agent. Refresh publishing access.');
            }
            $snapshot[$channel] = [$hire->id, $hire->scope_version, $current->revision ?? null];
        }

        return $snapshot;
    }

    public function remember(Request $request, Customer $business, array $intent, #[\SensitiveParameter] array $choices): void
    {
        $options = [];
        foreach ($choices as $option) {
            if (isset($intent['assignments'][$option['channel']])) {
                $options[Str::uuid()->toString()] = $option;
            }
        }
        if (! $options) {
            throw new ExecutionBlocked('No eligible publishing accounts were found. Check the accounts you manage and try again.');
        }
        $this->clear($request, $business);
        $id = Str::uuid()->toString();
        Cache::put($this->cacheKey($request, $business, $id), encrypt([
            'options' => $options, 'assignments' => $intent['assignments'], 'provider' => $intent['provider'],
            'client' => $intent['client'], 'until' => now()->addMinutes(10)->timestamp,
        ]), now()->addMinutes(10));
        $request->session()->put($this->sessionKey($business), $id);
    }

    public function view(Request $request, Customer $business): array
    {
        $pending = null;
        $id = $request->session()->get($this->sessionKey($business));
        if ($id && ($value = Cache::get($this->cacheKey($request, $business, $id)))) {
            $options = [];
            foreach (decrypt($value)['options'] as $key => $choice) {
                $options[] = ['id' => $key, 'channel' => $choice['channel'], 'label' => $choice['label']];
            }
            $pending = compact('id', 'options');
        }
        $data = [
            'pending' => $pending,
            'disconnectUrl' => route('agents.publishing.disconnect', $business),
            'cancelUrl' => route('agents.publishing.cancel', $business),
            'selectUrl' => route('agents.publishing.select', $business),
        ];
        foreach (array_keys(self::CHANNELS) as $provider) {
            $data[$provider] = ['ready' => $this->client($provider)->ready(),
                'url' => route('agents.publishing.connect', [$business, $provider])];
        }

        return $data;
    }

    public function finish(Request $request, Customer $business, string $id, array $selected): void
    {
        if ($id !== $request->session()->get($this->sessionKey($business))) {
            throw new ExecutionBlocked('This selection is no longer current. Open publishing access again.');
        }
        $key = $this->cacheKey($request, $business, $id);
        $cached = Cache::get($key);
        $this->clear($request, $business);
        if (! Cache::add($key.':finished', true, now()->addMinutes(10))) {
            throw new ExecutionBlocked('This selection has already been used.');
        }
        if (! $selected) {
            return;
        }
        $picker = $cached ? decrypt($cached) : null;
        if (! $picker || $picker['until'] <= now()->timestamp || $this->clientId($picker['provider']) !== $picker['client']
            || ! $this->client($picker['provider'])->ready()) {
            throw new ExecutionBlocked('This selection expired. Please sign in again.');
        }
        $choices = [];
        foreach ($selected as $option) {
            $choice = $picker['options'][$option] ?? null;
            if (! $choice || isset($choices[$choice['channel']])) {
                throw new ExecutionBlocked('Choose one of the listed accounts for each channel.');
            }
            $choices[$choice['channel']] = $choice['binding'];
        }

        DB::transaction(function () use ($business, $choices, $picker, $request) {
            $locked = Customer::lockForUpdate()->findOrFail($business->id);
            $this->tools->requireOwner($request->user(), $locked);
            $latest = $this->assignments($locked, array_keys($choices));
            foreach ($choices as $channel => $binding) {
                if ($latest[$channel] !== $picker['assignments'][$channel]) {
                    throw new ExecutionBlocked('An assignment changed during sign-in. Reconnect your account.');
                }
                $this->destinations->bind($locked, $channel, $binding, $request->user());
            }
        });
    }

    public function disconnect(User $user, Customer $business, string $channel, int $revision): void
    {
        DB::transaction(function () use ($user, $business, $channel, $revision) {
            $locked = Customer::lockForUpdate()->findOrFail($business->id);
            $this->tools->requireOwner($user, $locked);
            $bound = MarketingDestination::forCustomer($locked)->where('channel', $channel)->first();
            if (! $bound || ! $bound->binding || $bound->revision !== $revision) {
                throw new ExecutionBlocked('This account changed. Check publishing access and try again.');
            }
            $this->destinations->bind($locked, $channel, null);
        });
    }
}
