<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\ActivityLogger;
use App\Services\StorageHelper;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class CreateCampaignDraft
{
    public function save(Customer $customer, array $data, int $userId): Campaign
    {
        // Storage can take minutes. Use unique object keys before taking the
        // customer lock, then save all references with the draft in one commit.
        $paths = [];
        try {
            $uploads = $this->upload($data, $paths);

            return DB::transaction(function () use ($customer, $data, $userId, $uploads) {
                $owner = Customer::query()->lockForUpdate()->findOrFail($customer->id);
                // Another tab could have used the free build during the upload.
                if ($owner->resolvePlan()->slug === 'free' && $owner->campaigns()->exists()) {
                    throw ValidationException::withMessages([
                        'name' => 'Your free campaign is ready to review. Subscribe to deploy it or create more.',
                    ]);
                }

                $campaign = $owner->campaigns()->create(Arr::except($data, ['selected_pages', 'images', 'seed_images', 'videos']) + [
                    'approved_daily_budget' => null,
                    'strategy_generation_started_at' => now(),
                ]);
                $campaign->pages()->attach($data['selected_pages'] ?? []);
                foreach ($data['keywords'] ?? [] as $keyword) {
                    $owner->keywords()->updateOrCreate([
                        'campaign_id' => $campaign->id,
                        'keyword_text' => $keyword['text'],
                        'match_type' => $keyword['match_type'],
                    ], [
                        'status' => 'active',
                        'source' => 'wizard',
                        'added_by' => $userId,
                    ] + Arr::only($keyword, ['avg_monthly_searches', 'competition_index', 'intent', 'cluster', 'funnel_stage']));
                }
                $campaign->imageCollaterals()->createMany($uploads['images']);
                $campaign->videoCollaterals()->createMany($uploads['videos']);
                ActivityLogger::campaign('created', $campaign, [
                    'customer_id' => $owner->id,
                    'customer_name' => $owner->name,
                ]);

                return $campaign;
            });
        } catch (Throwable $e) {
            foreach ($paths as $path) {
                try {
                    StorageHelper::delete($path, throwOnFailure: true);
                } catch (Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            if ($e instanceof ValidationException) {
                throw $e;
            }
            report($e);

            throw ValidationException::withMessages([
                'campaign' => 'We could not save your campaign. Please try submitting the draft again.',
            ]);
        }
    }

    private function upload(array $data, array &$paths): array
    {
        $uploads = ['images' => [], 'videos' => []];
        foreach (['images', 'seed_images', 'videos'] as $field) {
            foreach ($data[$field] ?? [] as $file) {
                $type = $field === 'videos' ? 'videos' : 'images';
                $path = 'collateral/'.$type.'/wizard/'.Str::uuid().'.'.$file->extension();
                // Include a write whose final response may have been lost.
                $paths[] = $path;
                [$key, $url] = StorageHelper::put($path, $file->get(), $file->getMimeType());
                $uploads[$type][] = [
                    'platform' => $data['platforms'][0] ?? 'google',
                    'strategy_id' => null,
                    's3_path' => $key,
                    'cloudfront_url' => $url,
                    'is_active' => true,
                    'source' => 'uploaded',
                ] + match ($field) {
                    // Reference photos should never deploy as ads.
                    'seed_images' => ['is_seed' => true, 'should_deploy' => false],
                    'videos' => ['status' => 'completed'],
                    default => [],
                };
            }
        }

        return $uploads;
    }
}
