<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One owner-approved standard update on one operator-verified Google Business Profile. */
final class BusinessProfilePost implements ExecutionChannel
{
    private const POSTS = 'https://mybusiness.googleapis.com/v4/';

    private const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    public function prepare(Customer $business, #[\SensitiveParameter] array $binding, array $input): array
    {
        [$payload] = $this->preflight($business, $binding, $input);
        $preview = [
            'Business' => $business->name,
            'Google Business Profile' => 'Account #'.$binding['account_id'].' · Location #'.$binding['location_id'],
            'Update' => $payload['message'],
            'Learn more button' => $payload['cta_url'] ?? 'None',
            'Effect' => 'Submit one public update to Google. Google may review or reject it before it appears on Search and Maps.',
            'Undo' => 'Remove the post in Google Business Profile. People may already have seen or saved it.',
        ];
        if (isset($payload['image'])) {
            $image = $payload['image'];
            $preview['Photo'] = "Studio asset {$image['uuid']} · {$image['width']} × {$image['height']} px";
        }

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, #[\SensitiveParameter] array $binding, array $payload): array
    {
        $input = ['message' => $payload['message'] ?? null];
        if (isset($payload['cta_url'])) {
            $input['cta_url'] = $payload['cta_url'];
        }
        if (isset($payload['image'])) {
            $input['asset_uuid'] = $payload['image']['uuid'] ?? null;
        }
        [$current, $api] = $this->preflight($business, $binding, $input);
        ksort($current);
        ksort($payload);
        if ($payload !== $current) {
            throw new ExecutionBlocked('The Google profile, update or photo changed. Request a new preview.');
        }
        $body = ['languageCode' => 'en', 'summary' => $current['message'], 'topicType' => 'STANDARD'];
        if (isset($current['cta_url'])) {
            $body['callToAction'] = ['actionType' => 'LEARN_MORE', 'url' => $current['cta_url']];
        }
        if (isset($current['image'])) {
            try {
                $url = app(PostImages::class)->url($business, $current['image']);
                if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                    throw new RuntimeException;
                }
            } catch (Throwable) {
                throw new ExecutionBlocked('The approved photo is no longer available for publication.');
            }
            $body['media'] = [['mediaFormat' => 'PHOTO', 'sourceUrl' => $url]];
        }

        $parent = $current['parent'];
        try {
            // Publication has no safe replay. Neither an error nor a delayed readback means no post exists.
            $response = $api->post(self::POSTS.$parent, $body);
            $name = $response->json('name');
            if (! $response->successful() || ! is_string($name) || ! preg_match("~^{$parent}/[A-Za-z0-9_-]{1,128}$~D", $name)) {
                throw new RuntimeException;
            }
            $saved = $this->read($api, self::POSTS.$name);
            if (($saved['name'] ?? null) !== $name || ($saved['topicType'] ?? null) !== 'STANDARD'
                || ($saved['summary'] ?? null) !== $body['summary'] || ! empty($saved['scheduledTime'])
                || ($saved['callToAction']['actionType'] ?? null) !== ($body['callToAction']['actionType'] ?? null)
                || ($saved['callToAction']['url'] ?? null) !== ($body['callToAction']['url'] ?? null)
                || ! $this->samePhoto($body, $response->json(), $saved)) {
                throw new RuntimeException;
            }
            $summary = match ($saved['state'] ?? null) {
                'LIVE' => 'Google confirmed that the approved Business Profile update is live.',
                'PROCESSING' => 'Google accepted the update for processing. It is not live yet. Check its review status in Google Business Profile before posting again.',
                default => throw new RuntimeException,
            };
        } catch (Throwable) {
            throw new RuntimeException('Google could not confirm the update. Check the location’s posts before taking further action.');
        }

        // The reference uses operator-provided identifiers. Avoid retaining Google content or the private media URL.
        return ['reference' => 'Google Business Profile · Location #'.$binding['location_id'], 'summary' => $summary];
    }

    private function samePhoto(array $body, array $created, array $saved): bool
    {
        $media = $saved['media'] ?? [];
        if (! isset($body['media'])) {
            return $media === [];
        }
        if (! is_array($media) || count($media) !== 1 || ($media[0]['mediaFormat'] ?? null) !== 'PHOTO') {
            return false;
        }
        if (isset($media[0]['sourceUrl'])) {
            return $media[0]['sourceUrl'] === $body['media'][0]['sourceUrl'];
        }

        // Google may replace the upload URL with its own media identifier or hosted URL.
        foreach (['name', 'googleUrl'] as $key) {
            $value = $created['media'][0][$key] ?? null;
            if (is_string($value) && $value !== '' && ($media[0][$key] ?? null) === $value) {
                return true;
            }
        }

        return false;
    }

    /** @return array{array, PendingRequest} */
    private function preflight(Customer $business, #[\SensitiveParameter] array $binding, array $input): array
    {
        $account = $binding['account_id'] ?? null;
        $location = $binding['location_id'] ?? null;
        $known = (string) $business->google_my_business_account_id;
        if (! is_string($account) || ! preg_match('/^[1-9][0-9]{0,24}$/D', $account)
            || ! is_string($location) || ! preg_match('/^[1-9][0-9]{0,24}$/D', $location)
            || ! in_array($known, ['', $account, 'accounts/'.$account], true)) {
            throw new ExecutionBlocked('Check the assigned Google Business Profile account and location.');
        }
        $message = $input['message'] ?? null;
        if (array_diff_key($input, array_flip(['message', 'asset_uuid', 'cta_url']))
            || ! is_string($message) || ! mb_check_encoding($message, 'UTF-8') || mb_strlen($message) > 1500
            || trim($message) !== $message || ! preg_match('/[^\p{Z}\p{C}\s]/u', $message)
            || preg_match('/[\x00-\x09\x0B-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}<>]|:\/\/|www\.|[\p{L}\p{N}]\.(?:\p{L}{2,}|xn--|\d+\.\d+\.\d+)|(?:\d[\s.()\-]*){7,}/iu', $message)) {
            throw new ExecutionBlocked('Use plain update text up to 1,500 characters. Leave out phone numbers, markup and links.');
        }
        $parent = "accounts/{$account}/locations/{$location}/localPosts";
        $payload = compact('parent', 'message');
        $host = $this->website($business->website);
        if (array_key_exists('cta_url', $input)) {
            $url = $input['cta_url'];
            if (! is_string($url) || strlen($url) > 1024 || ! $host || $this->website($url) !== $host
                || ! preg_match('~^https://[a-z0-9.-]+(?:/[a-z0-9_\-]+)*/?$~iD', $url)) {
                throw new ExecutionBlocked('Choose a simple HTTPS link on the verified business website without query parameters.');
            }
            $payload['cta_url'] = $url;
        }
        if (array_key_exists('asset_uuid', $input)) {
            if (! is_string($input['asset_uuid']) || ! Str::isUuid($input['asset_uuid'])) {
                throw new ExecutionBlocked('Choose a valid Studio photo.');
            }
            $payload['image'] = app(PostImages::class)->snapshot($business, $input['asset_uuid']);
        }

        try {
            $api = $this->connect($binding);
            $manager = $this->read($api, "https://mybusinessaccountmanagement.googleapis.com/v1/accounts/{$account}");
            if (($manager['name'] ?? null) !== 'accounts/'.$account
                || ! in_array($manager['role'] ?? null, ['PRIMARY_OWNER', 'OWNER', 'MANAGER'], true)) {
                throw new ExecutionBlocked('A Google Business Profile owner or manager must grant access to this account.');
            }
            $profile = $this->read($api, "https://mybusinessbusinessinformation.googleapis.com/v1/locations/{$location}", [
                'readMask' => 'name,title,websiteUri,openInfo,metadata',
            ]);
            if (($profile['name'] ?? null) !== 'locations/'.$location || ! is_string($profile['title'] ?? null) || ! trim($profile['title'])
                || ($profile['metadata']['hasVoiceOfMerchant'] ?? null) !== true || ! empty($profile['metadata']['duplicateLocation'])
                || ($profile['openInfo']['status'] ?? null) !== 'OPEN') {
                throw new ExecutionBlocked('Confirm the assigned Google location is open, verified and in good standing.');
            }
            if (isset($payload['cta_url']) && $this->website($profile['websiteUri'] ?? null) !== $host) {
                throw new ExecutionBlocked('The profile website does not match the approved business website.');
            }

            // Google retired canOperateLocalPost. Check access to the account/location pair explicitly.
            $posts = $this->read($api, self::POSTS.$parent, ['pageSize' => 1, 'fields' => 'localPosts(name)']);
            if (array_diff_key($posts, ['localPosts' => true]) || ! is_array($posts['localPosts'] ?? []) || ! array_is_list($posts['localPosts'] ?? [])) {
                throw new ExecutionBlocked('Google could not confirm access to the selected location’s posts.');
            }
            foreach ($posts['localPosts'] ?? [] as $post) {
                if (! is_string($post['name'] ?? null) || ! str_starts_with($post['name'], $parent.'/')) {
                    throw new ExecutionBlocked('Google could not confirm the selected location belongs to this account.');
                }
            }
            $payload['snapshot'] = hash('sha256', json_encode([$business->getKey(), $manager['role'], $profile['title'],
                $profile['websiteUri'] ?? null, $profile['metadata']['placeId'] ?? null, $payload], JSON_THROW_ON_ERROR));

            return [$payload, $api];
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (Throwable) {
            throw new ExecutionBlocked('Google could not verify the location and posting permissions.');
        }
    }

    private function website(mixed $url): ?string
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || array_intersect_key($parts, array_flip(['port', 'user', 'pass']))) {
            return null;
        }

        return strtolower($parts['host']);
    }

    /** Use only an explicitly bound, separate Business Profile OAuth connection. */
    private function connect(#[\SensitiveParameter] array $binding): PendingRequest
    {
        $id = config('services.agent_google_business.client_id');
        $secret = config('services.agent_google_business.client_secret');
        $refresh = $binding['refresh_token'] ?? null;
        foreach ([$id, $secret, $refresh] as $value) {
            if (! is_string($value) || trim($value) === '' || trim($value) !== $value) {
                throw new ExecutionBlocked('Connect a dedicated Google Business Profile publishing client.');
            }
        }
        foreach (['agent_google_login', 'agent_google', 'agent_ads.google_ads', 'google'] as $other) {
            if ($id === config("services.{$other}.client_id") || $secret === config("services.{$other}.client_secret")) {
                throw new ExecutionBlocked('Use a separate Google Business Profile publishing client.');
            }
        }
        $token = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
            ->post('https://oauth2.googleapis.com/token', [
                'client_id' => $id, 'client_secret' => $secret, 'refresh_token' => $refresh, 'grant_type' => 'refresh_token',
            ]);
        $access = $token->json('access_token');
        if (! $token->ok() || ! is_string($access) || ! trim($access) || $token->json('token_type') !== 'Bearer'
            || $token->json('scope') !== self::SCOPE) {
            throw new ExecutionBlocked('Reconnect Google with just the Business Profile management permission.');
        }

        return Http::withToken($access)->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    private function read(#[\SensitiveParameter] PendingRequest $api, string $url, array $query = []): array
    {
        $response = $api->get($url, $query);
        $data = $response->json();
        if (! $response->ok() || ! is_array($data) || isset($data['error'])) {
            throw new ExecutionBlocked('Check Google Business Profile account and post access.');
        }

        return $data;
    }
}
