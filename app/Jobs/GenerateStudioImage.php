<?php

namespace App\Jobs;

use App\Models\StudioAsset;
use App\Services\Creative\StudioContext;
use App\Services\Creative\StudioFiles;
use App\Services\Creative\StudioImages;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class GenerateStudioImage implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $assetId) {}

    public function handle(StudioWorkspace $studio, StudioFiles $files, StudioImages $images, StudioContext $context): void
    {
        $query = StudioAsset::forCustomer($this->customerId)->whereKey($this->assetId);
        if (! (clone $query)->where('status', 'queued')->update(['status' => 'running'])) {
            return;
        }
        $asset = $query->firstOrFail();
        $started = microtime(true);
        $stage = 'access';
        try {
            $settings = $asset->settings;
            if (! $studio->current($asset) || $settings['model'] !== config('ai.models.studio_image')) {
                $this->cancel();

                return;
            }

            $log = ['asset_id' => $this->assetId, 'customer_id' => $this->customerId, 'model' => $settings['model'],
                'kind' => $asset->kind, 'format' => $asset->format];
            Log::info('Studio image started', $log);
            $stage = 'reference';
            $references = [];
            if ($asset->parent_uuid) {
                $parent = StudioAsset::forCustomer($this->customerId)->where('agent_hire_id', $asset->agent_hire_id)
                    ->where('status', 'ready')->where('uuid', $asset->parent_uuid)->firstOrFail();
                $references[] = $files->read($parent->path());
            }
            $logo = $settings['brand']['logo_ref'];
            if ($logo) {
                $references[] = $files->read($files->logo($this->customerId, $logo));
            }

            $stage = 'generation';
            $prompt = $context->prompt($settings['prompt'], $settings['brand'], $settings['variant'], (bool) $asset->parent_uuid, (bool) $logo);
            $bytes = $images->generate($this->customerId, $prompt, StudioImages::formats()[$asset->format]['ratio'], $references);
            if (! $studio->current($asset)) {
                $this->cancel();

                return;
            }

            $stage = 'storage';
            $files->finish($asset, $bytes);
            Log::info('Studio image ready', $log + ['elapsed_ms' => (int) ((microtime(true) - $started) * 1000)]);
        } catch (Throwable $e) {
            // Provider exceptions can contain prompts or inline image data. Keep failed_jobs safe.
            $this->failed($e);
            throw new RuntimeException("Studio image {$this->assetId} failed during {$stage} (".get_class($e).').');
        }
    }

    private function cancel(): void
    {
        StudioAsset::forCustomer($this->customerId)->whereKey($this->assetId)->where('status', 'running')
            ->update(['status' => 'failed', 'error' => 'Access, logo or model changed. Please review your settings and try again.']);
    }

    public function failed(?Throwable $error): void
    {
        StudioAsset::forCustomer($this->customerId)->whereKey($this->assetId)->whereIn('status', ['running', 'queued'])
            ->update(['status' => 'failed', 'error' => 'Could not finish the image. Try a different prompt or try again later.']);
    }
}
