<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\Creative\StudioFiles;
use App\Services\Creative\StudioImages;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

class PostImages
{
    private const LIFETIME = 600;

    private const PORTRAIT = 'instagram-portrait';

    private const UNAVAILABLE = 'Choose a current, approved Creative Studio image in this business. The original must be a JPEG of up to 8 MB.';

    public function __construct(private readonly StudioWorkspace $studio, private readonly StudioFiles $files) {}

    /** @return array{uuid:string, digest:string, width:int, height:int, variant?:string} */
    public function snapshot(Customer $business, string $uuid, bool $instagram = false): array
    {
        return $this->load($business, $uuid, $instagram)[0];
    }

    /** Mint a bearer URL only at execution, never for a review, a report or MCP. */
    public function url(Customer $business, array $image): string
    {
        $this->verifiedBytes($business, $image);
        $origin = rtrim((string) config('app.url'), '/');
        if (! preg_match('~^https://[a-z0-9.-]+$~iD', $origin) || ! filter_var($origin, FILTER_VALIDATE_URL)) {
            throw new ExecutionBlocked('Set the public HTTPS SiteToSpend address before publishing an image.');
        }

        try {
            // Do not take the host from a browser request or mutate the shared URL generator.
            $urls = clone URL::getFacadeRoot();
            $urls->setRequest(Request::create($origin));
            $urls->useOrigin($origin);
            $urls->forceScheme('https');
            $claim = Crypt::encryptString(json_encode([
                'purpose' => 'post-image', 'business' => $business->id, 'image' => $image,
            ], JSON_THROW_ON_ERROR));

            return $urls->temporarySignedRoute('agents.post-image', now()->addSeconds(self::LIFETIME), ['claim' => $claim]);
        } catch (Throwable) {
            throw new ExecutionBlocked('The temporary image link could not be created.');
        }
    }

    /** Only the signed, encrypted claim can identify an approved image on the delivery route. */
    public function forProvider(Request $request): string
    {
        $query = $request->query();
        $token = $query['claim'] ?? null;
        $expires = $query['expires'] ?? null;
        if (! $request->isSecure() || $request->getSchemeAndHttpHost() !== rtrim((string) config('app.url'), '/')
            || count($query) !== 3 || ! is_string($token) || strlen($token) > 2048 || ! is_string($query['signature'] ?? null)
            || ! is_string($expires) || ! ctype_digit($expires) || (int) $expires <= now()->timestamp
            || (int) $expires > now()->timestamp + self::LIFETIME || ! $request->hasValidSignature()) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }

        $claim = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        if (($claim['purpose'] ?? null) !== 'post-image' || ! is_int($claim['business'] ?? null) || ! is_array($claim['image'] ?? null)) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }

        return $this->verifiedBytes(Customer::findOrFail($claim['business']), $claim['image']);
    }

    /** Used for both the private owner review and the signed provider download. */
    public function verifiedBytes(Customer $business, array $image): string
    {
        if (! is_string($image['uuid'] ?? null)) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }
        [$current, $bytes] = $this->load($business, $image['uuid'], ($image['variant'] ?? null) === self::PORTRAIT);
        if (count($image) !== count($current)) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }
        foreach ($current as $key => $value) {
            if (($image[$key] ?? null) !== $value) {
                throw new ExecutionBlocked('The approved image changed. Prepare a new preview.');
            }
        }

        return $bytes;
    }

    /** Load the exact original once. The bytes checked here are the bytes served. */
    private function load(Customer $business, string $uuid, bool $instagram): array
    {
        if (! Str::isUuid($uuid)) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }

        try {
            $eligible = StudioAsset::forCustomer($business)
                ->where('uuid', $uuid)->where('status', 'ready')->whereNotNull('approved_at')->whereNotNull('approved_by');
            $asset = $eligible->first();
            if (! $asset || ! $this->studio->current($asset)) {
                throw new ExecutionBlocked(self::UNAVAILABLE);
            }
            $approver = User::find($asset->approved_by);
            if (! $approver || $approver->banned_at || ! $approver->hasVerifiedEmail() || ! $approver->isOwnerOf($business)) {
                throw new ExecutionBlocked(self::UNAVAILABLE);
            }
            $bytes = $this->files->read($asset->path());
            $size = strlen($bytes) <= 8 * 1024 * 1024 && str_ends_with($bytes, "\xff\xd9") ? @getimagesizefromstring($bytes) : false;
            if (! $size || $size[2] !== IMAGETYPE_JPEG || max($size[0], $size[1]) > 2048 || ! @imagecreatefromstring($bytes)) {
                throw new ExecutionBlocked(self::UNAVAILABLE);
            }

            $source = hash('sha256', $bytes);
            $variant = [];
            // A one-pixel rounding error at the 4:5 boundary can reject a Studio portrait.
            // Do not recrop other sizes, including tiny images with a materially different aspect ratio.
            $shortfall = 4 * $size[1] - 5 * $size[0];
            if ($instagram && $size[0] + 1 >= 320 && $shortfall > 0 && $shortfall <= 5) {
                $bytes = app(StudioImages::class)->export($bytes, 'portrait', []);
                $size = strlen($bytes) <= 8 * 1024 * 1024 && str_ends_with($bytes, "\xff\xd9") ? @getimagesizefromstring($bytes) : false;
                if (! $size || $size[2] !== IMAGETYPE_JPEG || $size[0] !== 1080 || $size[1] !== 1350) {
                    throw new ExecutionBlocked(self::UNAVAILABLE);
                }
                $variant = ['variant' => self::PORTRAIT];
            }

            // Honour a withdrawal during either the private storage read or the local export.
            if (! $eligible->whereKey($asset->id)->where('approval_version', $asset->approval_version)
                ->where('approved_at', $asset->getRawOriginal('approved_at'))->where('approved_by', $asset->approved_by)->exists()) {
                throw new ExecutionBlocked(self::UNAVAILABLE);
            }
            $digest = hash('sha256', json_encode([
                $asset->customer_id, $asset->agent_hire_id, $asset->uuid, $asset->approved_by,
                // An immediate withdrawal and reapproval can share the same timestamp.
                $asset->getRawOriginal('approved_at'), $asset->approval_version, $source,
                ...($variant ? [self::PORTRAIT, hash('sha256', $bytes)] : []),
            ], JSON_THROW_ON_ERROR));

            return [['uuid' => $asset->uuid, 'digest' => $digest, 'width' => $size[0], 'height' => $size[1]] + $variant, $bytes];
        } catch (Throwable) {
            throw new ExecutionBlocked(self::UNAVAILABLE);
        }
    }
}
