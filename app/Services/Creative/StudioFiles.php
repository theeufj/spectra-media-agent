<?php

namespace App\Services\Creative;

use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\StudioBrand;
use App\Services\StorageHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final readonly class StudioFiles
{
    public function __construct(private StudioImages $images) {}

    public function read(string $path): string
    {
        $bytes = Storage::disk(config('filesystems.private_disk'))->get($path);
        if (! $bytes) {
            throw new RuntimeException('Could not load a private studio image.');
        }

        return $bytes;
    }

    public function logo(int $customerId, string $ref): string
    {
        return "studio/{$customerId}/logos/{$ref}.png";
    }

    public function saveBrand(Customer $customer, array $data, ?string $logo): void
    {
        $id = $customer->id;
        $ref = $logo ? (string) Str::uuid() : null;
        if ($ref && ! StorageHelper::putPrivate($this->logo($id, $ref), $this->images->normaliseLogo($logo), 'image/png')) {
            throw new RuntimeException('Could not store the brand logo.');
        }
        try {
            $replaced = DB::transaction(function () use ($id, $data, $ref) {
                Customer::whereKey($id)->lockForUpdate()->firstOrFail();
                $brand = StudioBrand::forCustomer($id)->first() ?? new StudioBrand;
                $old = $brand->settings['logo_ref'] ?? null;
                $new = $ref ?? (empty($data['remove_logo']) ? $old : null);
                $brand->customer_id = $id;
                $brand->settings = [
                    'name' => $data['name'], 'colour' => $data['colour'], 'voice' => $data['voice'] ?? '', 'logo_ref' => $new,
                ];
                $brand->save();

                return $new !== $old ? $old : null;
            });
        } catch (Throwable $e) {
            if ($ref) {
                $this->remove([$this->logo($id, $ref)]);
            }
            throw $e;
        }
        if ($replaced) {
            $this->remove([$this->logo($id, $replaced)]);
        }
    }

    /** Expose neither file until both writes and the final state transition succeed. */
    public function finish(StudioAsset $asset, string $jpeg): void
    {
        if (! $asset->exists) {
            $asset->setUniqueIds();
        }
        $saved = false;
        try {
            if (! StorageHelper::putPrivate($asset->path(), $jpeg, 'image/jpeg')
                || ! StorageHelper::putPrivate($asset->path(true), $this->images->thumbnail($jpeg), 'image/jpeg')) {
                throw new RuntimeException('Could not store the studio image.');
            }

            if ($asset->exists) {
                $saved = StudioAsset::forCustomer($asset->customer_id)->whereKey($asset->id)
                    ->where('status', 'running')->update(['status' => 'ready', 'settings' => $asset->getAttributes()['settings']]) === 1;
            } else {
                $asset->status = 'ready';
                $saved = $asset->save();
            }
            if (! $saved) {
                throw new RuntimeException('The image is no longer current.');
            }
        } finally {
            if (! $saved) {
                $this->remove([$asset->path(), $asset->path(true)]);
            }
        }
    }

    private function remove(array $paths): void
    {
        Storage::disk(config('filesystems.private_disk'))->delete($paths);
    }
}
