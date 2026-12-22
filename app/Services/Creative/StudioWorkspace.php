<?php

namespace App\Services\Creative;

use App\Jobs\GenerateStudioImage;
use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\StudioBrand;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class StudioWorkspace
{
    private const MONTHLY_LIMIT = 100;

    public function __construct(private AgentTools $tools, private AgentCatalogue $catalogue) {}

    /** Same invitation and role rules as the Ad Creative Producer brief. */
    public function hire(Customer $customer): ?AgentHire
    {
        if (! $customer->website || ! $customer->agent_invite_only || $customer->hasAdvertising()
            || $customer->is_sandbox || ! $this->catalogue->enabledFor($customer->id)) {
            return null;
        }

        return $customer->agentHires()->whereIn('id', $this->tools->assignmentIds($customer, 'brief'))
            ->where('role', 'ad_creative_producer')->where('settings->invited', true)->first();
    }

    public function access(User $user, Customer $customer): AgentHire
    {
        $this->tools->requireOwner($user, $customer);

        return $this->hire($customer) ?? abort(404);
    }

    /**
     * Read current permissions again after the provider returns.
     *
     * @phpstan-impure
     */
    public function current(StudioAsset $asset): bool
    {
        $user = User::find($asset->user_id);
        $customer = Customer::find($asset->customer_id);
        if (! $user || ! $customer || $user->banned_at || ! $user->hasVerifiedEmail() || ! $user->isOwnerOf($customer)
            || $this->hire($customer)?->id !== $asset->agent_hire_id) {
            return false;
        }
        $logo = $asset->settings['brand']['logo_ref'] ?? null;

        return ! $logo || $this->brand($customer)['logo_ref'] === $logo;
    }

    public function brand(Customer $customer): array
    {
        return StudioBrand::forCustomer($customer)->first()->settings ?? [
            'name' => Str::substr($customer->name, 0, 80), 'colour' => '#16324f', 'voice' => '', 'logo_ref' => null,
        ];
    }

    public function quota(Customer $customer): array
    {
        $used = StudioAsset::forCustomer($customer)->whereIn('kind', ['generate', 'edit'])
            ->where('created_at', '>=', now()->startOfMonth())->count();

        return ['used' => $used, 'limit' => self::MONTHLY_LIMIT, 'remaining' => max(0, self::MONTHLY_LIMIT - $used)];
    }

    /** Reserve even failed attempts. A lost response may already have incurred a provider charge. */
    public function queue(User $user, Customer $customer, array $data): void
    {
        DB::transaction(function () use ($customer, $user, $data) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $hire = $this->access($user, $business);
            $parent = $data['parent_uuid'] ?? null;
            if ($parent) {
                StudioAsset::forCustomer($business)->where('agent_hire_id', $hire->id)
                    ->where('status', 'ready')->where('uuid', $parent)->firstOrFail();
            }
            $count = (int) $data['count'];
            $active = StudioAsset::forCustomer($business)->whereIn('status', ['running', 'queued'])->count();
            if ($active + $count > 3) {
                throw ValidationException::withMessages(['studio' => 'Up to three images can run at once. Wait for the current images to finish.']);
            }
            if ($count > $this->quota($business)['remaining']) {
                throw ValidationException::withMessages(['studio' => 'This request exceeds the remaining images for this month.']);
            }

            $brand = $this->brand($business);
            if (empty($data['use_logo'])) {
                $brand['logo_ref'] = null;
            } elseif (! $brand['logo_ref']) {
                throw ValidationException::withMessages(['studio' => 'Save a logo in your brand kit first.']);
            }
            for ($variant = 1; $variant <= $count; $variant++) {
                $asset = new StudioAsset;
                $asset->customer_id = $business->id;
                $asset->agent_hire_id = $hire->id;
                $asset->user_id = $user->id;
                $asset->parent_uuid = $parent;
                $asset->kind = $parent ? 'edit' : 'generate';
                $asset->format = $data['format'];
                $asset->status = 'queued';
                $title = $data['title'] ?? Str::limit($data['prompt'], 48);
                $asset->settings = [
                    'title' => $count > 1 ? Str::substr($title, 0, 96)." · {$variant}" : $title,
                    'prompt' => $data['prompt'], 'variant' => $variant, 'brand' => $brand,
                    'model' => config('ai.models.studio_image'),
                ];
                $asset->save();
                // Space the batch before workers start their timeout clocks.
                $delay = ($active + $variant - 1) * max(0, (int) config('ai.gemini_images.interval_seconds'));
                GenerateStudioImage::dispatch($business->id, $asset->id)->delay($delay)->afterCommit();
            }
        });
    }
}
