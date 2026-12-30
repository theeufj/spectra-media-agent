<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Resolve a verified Page and freeze only owner-visible data, never access tokens or image URLs. */
final class MetaPage
{
    public static function preview(Customer $business, #[\SensitiveParameter] array $binding, array $input, bool $instagram): array
    {
        [$payload] = self::preflight($business, $binding, $input, $instagram);

        return $payload;
    }

    /** @return array{PendingRequest, ?string} */
    public static function approved(Customer $business, #[\SensitiveParameter] array $binding, array $payload, bool $instagram): array
    {
        $input = ['message' => $payload['message'] ?? null];
        if (array_key_exists('image', $payload)) {
            $input['asset_uuid'] = is_array($payload['image']) ? ($payload['image']['uuid'] ?? null) : null;
        }
        [$current, $page] = self::preflight($business, $binding, $input, $instagram);
        $image = $current['image'] ?? null;
        if ($image !== null) {
            ksort($payload['image']);
            ksort($current['image']);
        }
        ksort($payload);
        ksort($current);
        if ($payload !== $current) {
            throw new ExecutionBlocked('The account, text or image changed. Request a new preview.');
        }

        $url = $image === null ? null : app(PostImages::class)->url($business, $image);
        if ($url !== null && (! str_starts_with($url, 'https://') || ! filter_var($url, FILTER_VALIDATE_URL))) {
            throw new ExecutionBlocked('The image needs a temporary HTTPS link for Meta.');
        }

        return [$page, $url];
    }

    public static function imageLabel(array $image): string
    {
        return $image['width'].' × '.$image['height'].' px · '.(isset($image['variant']) ? '4:5 portrait export · ' : '').$image['uuid'];
    }

    /** @return array{array, PendingRequest} */
    private static function preflight(Customer $business, #[\SensitiveParameter] array $binding, array $input, bool $instagram): array
    {
        $message = $input['message'] ?? null;
        $limit = $instagram ? 2200 : 2000;
        if (array_diff(array_keys($input), ['message', 'asset_uuid'])
            || ! is_string($message) || ! mb_check_encoding($message, 'UTF-8') || mb_strlen($message) > $limit
            || trim($message) !== $message || ! preg_match('/[^\p{Z}\p{C}\s]/u', $message)
            || preg_match('/[\x00-\x09\x0B-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}<>]|@\[|:\/\//u', $message)) {
            throw new ExecutionBlocked('Enter up to '.number_format($limit).' characters of plain post text without links, markup or surrounding spaces.');
        }
        // Dots are valid in Instagram mentions. Keep the original text unchanged for approval and publishing.
        $check = $instagram ? preg_replace('/(?<![\w@])@[a-z0-9._]{1,30}(?![a-z0-9._])/iu', '', $message) : $message;
        if ($check === null || preg_match('/www\.|[\p{L}\p{N}]\.(?:\p{L}{2,}|xn--|\d+\.\d+\.\d+)/iu', $check)) {
            throw new ExecutionBlocked('Remove links from your post text.');
        }
        if ($instagram && (substr_count($message, '#') > 30 || substr_count($message, '@') > 20)) {
            throw new ExecutionBlocked('Limit the Instagram caption to 30 hashtags and 20 mentions.');
        }

        $extra = [];
        if ($instagram || array_key_exists('asset_uuid', $input)) {
            $uuid = $input['asset_uuid'] ?? null;
            if (! is_string($uuid) || ! Str::isUuid($uuid)) {
                throw new ExecutionBlocked('Select a Creative Studio image.');
            }
            $image = app(PostImages::class)->snapshot($business, $uuid, $instagram);
            if ($instagram && ($image['width'] * 5 < $image['height'] * 4 || $image['width'] * 100 > $image['height'] * 191)) {
                throw new ExecutionBlocked('Choose an Instagram photo with an aspect ratio between 4:5 and 1.91:1.');
            }
            $extra['image'] = $image;
        }

        [$page, $name, $identity, $version, $id] = self::connection($business, $binding, $instagram);
        $extra += $identity;
        // Preserve existing text-only approval fingerprints.
        $snapshot = hash('sha256', json_encode([$business->getKey(), $version, $id, $name, $message, ...$extra], JSON_THROW_ON_ERROR));

        return [['page_id' => $id, 'name' => $name, 'message' => $message, 'snapshot' => $snapshot] + $extra, $page];
    }

    /** Resolve the same current destination for publication and read-only receipt checks.
     * @return array{PendingRequest, string, array, string, string}
     */
    private static function connection(Customer $business, #[\SensitiveParameter] array $binding, bool $instagram): array
    {
        $version = config('services.facebook.graph_version');
        // An invalid or revoked owner grant must never fall back to the platform credential.
        $ownerGrant = array_key_exists('page_token', $binding);
        $credential = $ownerGrant ? $binding['page_token'] : config('services.facebook.system_user_token');
        $id = $binding['page_id'] ?? null;
        $known = (string) $business->facebook_page_id;
        $instagramId = $binding['instagram_id'] ?? null;
        if (! self::validId($id) || ($instagram && ! self::validId($instagramId))
            || (ctype_digit($known) && $known !== $id)
            || ! is_string($version) || ! preg_match('/^v[1-9][0-9]{0,2}\.[0-9]$/D', $version)
            || ! self::validToken($credential)) {
            throw new ExecutionBlocked('Check the assigned Facebook Page and platform publishing access.');
        }

        $extra = [];
        try {
            $fields = 'id,name,is_published'.($ownerGrant ? '' : ',access_token').($instagram ? ',instagram_business_account{id,username}' : '');
            $response = self::graph($version, $credential)->get($id, ['fields' => $fields]);
            $token = $ownerGrant ? $credential : $response->json('access_token');
            $name = $response->json('name');
            if (! $response->ok() || $response->json('id') !== $id || $response->json('is_published') !== true
                || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 300
                || ! self::validToken($token)) {
                throw new RuntimeException;
            }
            if ($instagram) {
                $username = $response->json('instagram_business_account.username');
                if ($response->json('instagram_business_account.id') !== $instagramId
                    || ! is_string($username) || ! preg_match('/^[a-z0-9._]{1,30}$/iD', $username)) {
                    throw new RuntimeException;
                }
                $extra['instagram_id'] = $instagramId;
                $extra['username'] = $username;
            }

            $page = self::graph($version, $token);
            $identity = $page->get('me', ['fields' => 'id']);
            if (! $identity->ok() || $identity->json('id') !== $id) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new ExecutionBlocked($instagram
                ? 'Check the published Page, its linked professional Instagram account and Meta permissions.'
                : 'Could not confirm access to the published Facebook Page. Check Page permissions.');
        }

        return [$page, $name, $extra, $version, $id];
    }

    /** This read never exposes a publishing client to a reporting caller. */
    public static function engagement(Customer $business, #[\SensitiveParameter] array $binding, bool $instagram, mixed $reference): int
    {
        if (! self::validId($binding['page_id'] ?? null) || ! is_string($reference) || ($instagram ? ! self::validId($reference)
            : ! preg_match('/^'.preg_quote($binding['page_id'], '/').'_[1-9][0-9]{0,24}$/D', $reference))) {
            throw new ExecutionBlocked('No confirmed publication reference is available.');
        }
        [$page] = self::connection($business, $binding, $instagram);
        try {
            $response = $page->get($reference, ['fields' => $instagram ? 'id,owner,like_count' : 'id,from,is_published,reactions.limit(0).summary(true)']);
            $valid = $response->ok() && $response->json('id') === $reference && ($instagram
                ? $response->json('owner.id') === $binding['instagram_id']
                : $response->json('from.id') === $binding['page_id'] && $response->json('is_published') === true);
            $count = $response->json($instagram ? 'like_count' : 'reactions.summary.total_count');
        } catch (Throwable) {
            throw new ExecutionBlocked('Could not read engagement from Meta. Check access and try again later.');
        }
        if (! $valid || ! is_int($count) || $count < 0) {
            throw new ExecutionBlocked('Meta did not confirm this post and its engagement count. No result was saved.');
        }

        return $count;
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,24}$/D', $id) === 1;
    }

    public static function validToken(#[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && preg_match('/^[!-~]{1,4096}$/D', $token) === 1;
    }

    private static function graph(string $version, #[\SensitiveParameter] string $token): PendingRequest
    {
        return Http::baseUrl("https://graph.facebook.com/{$version}")->withToken($token)
            ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }
}
