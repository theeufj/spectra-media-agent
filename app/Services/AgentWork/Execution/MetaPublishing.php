<?php

namespace App\Services\AgentWork\Execution;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

/** Facebook Login for organic publishing. Never request advertising access or retain the user token. */
class MetaPublishing
{
    private const BASE = ['pages_show_list', 'pages_read_engagement'];

    private const PORTFOLIO = 'business_management';

    private const CHANNELS = [
        'facebook' => ['pages_manage_posts'],
        'instagram' => ['instagram_basic', 'instagram_content_publish'],
    ];

    private const RECONNECT = 'Meta could not confirm publishing access. Sign in again and choose a published Page you manage.';

    public function ready(): bool
    {
        $secret = config('services.agent_meta_publish.client_secret');
        $version = config('services.facebook.graph_version');

        return MetaPage::validId(config('services.agent_meta_publish.client_id'))
            && is_string($secret) && preg_match('/^[!-~]+$/D', $secret)
            && is_string($version) && preg_match('/^v[1-9][0-9]{0,2}\.[0-9]$/D', $version);
    }

    public function authorizeUrl(string $redirect, string $state, array $channels, #[SensitiveParameter] string $verifier, bool $portfolio = false): string
    {
        if (blank($state)) {
            throw new ExecutionBlocked('Restart the Meta connection.');
        }
        $scopes = $this->scopes($channels, $verifier, $portfolio);
        $version = config('services.facebook.graph_version');

        return "https://www.facebook.com/{$version}/dialog/oauth?".http_build_query([
            'client_id' => config('services.agent_meta_publish.client_id'),
            'redirect_uri' => $redirect, 'response_type' => 'code', 'state' => $state,
            'scope' => implode(',', $scopes), 'auth_type' => 'rerequest',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Only channel and label may be presented to the owner. Keep the binding on the server. */
    public function choices(string $redirect, #[SensitiveParameter] string $code, array $channels, #[SensitiveParameter] string $verifier, bool $portfolio = false): array
    {
        if (blank($code)) {
            throw new ExecutionBlocked(self::RECONNECT);
        }
        $scopes = $this->scopes($channels, $verifier, $portfolio);
        try {
            $short = $this->token(['code' => $code, 'redirect_uri' => $redirect, 'code_verifier' => $verifier]);
            $long = $this->token(['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short]);
            $api = $this->graph()->withToken($long);
            $permissions = $api->get('me/permissions', ['limit' => 100]);
            $granted = [];
            if (! $permissions->ok() || $permissions->json('error') || ! is_array($permissions->json('data')) || $permissions->json('paging.next')) {
                throw new ExecutionBlocked(self::RECONNECT);
            }
            foreach ($permissions->json('data') as $permission) {
                if (($permission['status'] ?? null) === 'granted' && is_string($permission['permission'] ?? null)) {
                    $granted[] = $permission['permission'];
                }
            }
            if (array_diff($scopes, $granted)) {
                throw new ExecutionBlocked('Meta did not grant all selected permissions. Reconnect and allow access or choose fewer channels.');
            }

            // Grant history can include the other organic channel. Never accept a paid advertising grant.
            if (array_intersect(['ads_management', 'ads_read'], $granted)) {
                throw new ExecutionBlocked('Use a separate Meta connection for organic posts without advertising permissions.');
            }

            if (! $portfolio && in_array(self::PORTFOLIO, $granted, true)) {
                throw new ExecutionBlocked('Meta included previous business access. Select the business portfolio option or remove that permission in Meta before reconnecting.');
            }

            // Portfolio Pages appear in the same read-only Page list. Do not fetch or store the managed businesses.
            $choices = $this->pages($api, $channels);
            if (! $choices && ! $portfolio) {
                throw new ExecutionBlocked('No eligible accounts found. If your Page belongs to a Meta business portfolio, select the portfolio option in Manage access and reconnect.');
            }

            return $choices;
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (Throwable) {
            // Never propagate credentials, provider errors or request URLs to the portal or logs.
            throw new ExecutionBlocked(self::RECONNECT);
        }
    }

    private function scopes(array $channels, #[SensitiveParameter] string $verifier, bool $portfolio): array
    {
        if (! $this->ready() || ! $channels || ! array_is_list($channels) || ! preg_match('/^[a-zA-Z0-9._~-]{43,128}$/D', $verifier)) {
            throw new ExecutionBlocked('Choose an available Meta publishing channel.');
        }
        $scopes = self::BASE;
        foreach ($channels as $channel) {
            if (! is_string($channel) || ! isset(self::CHANNELS[$channel])) {
                throw new ExecutionBlocked('Choose Facebook or Instagram for organic publishing.');
            }
            array_push($scopes, ...self::CHANNELS[$channel]);
        }

        if ($portfolio) {
            $scopes[] = self::PORTFOLIO;
        }

        return array_unique($scopes);
    }

    private function graph(): PendingRequest
    {
        return Http::baseUrl('https://graph.facebook.com/'.config('services.facebook.graph_version'))
            ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    private function token(#[SensitiveParameter] array $fields): string
    {
        $response = $this->graph()->asForm()->post('oauth/access_token', $fields + [
            'client_id' => config('services.agent_meta_publish.client_id'),
            'client_secret' => config('services.agent_meta_publish.client_secret'),
        ]);
        $token = $response->json('access_token');
        if (! $response->ok() || $response->json('error') || ! MetaPage::validToken($token)
            || ! is_string($response->json('token_type')) || strtolower($response->json('token_type')) !== 'bearer') {
            throw new ExecutionBlocked(self::RECONNECT);
        }

        return $token;
    }

    private function pages(#[SensitiveParameter] PendingRequest $api, array $channels): array
    {
        $instagram = in_array('instagram', $channels, true);
        $facebook = in_array('facebook', $channels, true);
        $query = ['fields' => 'id,name,tasks,is_published,access_token'.($instagram ? ',instagram_business_account{id,username}' : ''), 'limit' => 50];
        $choices = [];
        for ($batch = 0; $batch < 4; $batch++) {
            $response = $api->get('me/accounts', $query);
            $pages = $response->json('data');
            if (! $response->ok() || $response->json('error') || ! is_array($pages) || ! array_is_list($pages)) {
                throw new ExecutionBlocked(self::RECONNECT);
            }
            foreach ($pages as $page) {
                $id = $page['id'] ?? null;
                $name = $page['name'] ?? null;
                $token = $page['access_token'] ?? null;
                $tasks = $page['tasks'] ?? null;
                if (! MetaPage::validId($id) || ! MetaPage::validToken($token) || ($page['is_published'] ?? null) !== true
                    || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 300 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name)
                    || ! is_array($tasks) || ! array_all($tasks, fn ($task) => is_string($task))) {
                    continue;
                }
                $binding = ['page_id' => $id, 'page_token' => $token];
                $canCreate = array_intersect($tasks, ['CREATE_CONTENT', 'PROFILE_PLUS_CREATE_CONTENT', 'PROFILE_PLUS_FULL_CONTROL']);
                if ($facebook && $canCreate) {
                    $choices['facebook/'.$id] = ['channel' => 'facebook', 'label' => "{$name} (#{$id})", 'binding' => $binding];
                }
                $account = $page['instagram_business_account']['id'] ?? null;
                $username = $page['instagram_business_account']['username'] ?? null;
                if ($instagram && ($canCreate || in_array('MANAGE', $tasks, true))
                    && MetaPage::validId($account) && is_string($username) && preg_match('/^[a-z0-9._]{1,30}$/iD', $username)) {
                    $choices['instagram/'.$account] = ['channel' => 'instagram', 'label' => "@{$username} (#{$account}) · {$name}",
                        'binding' => $binding + ['instagram_id' => $account]];
                }
            }
            if (! $response->json('paging.next')) {
                return array_values($choices);
            }
            // Never follow a provider-supplied URL. It can contain a user token.
            $after = $response->json('paging.cursors.after');
            if (! is_string($after) || $after === '' || strlen($after) > 4096 || $after === ($query['after'] ?? null)) {
                throw new ExecutionBlocked(self::RECONNECT);
            }
            $query['after'] = $after;
        }

        throw new ExecutionBlocked('Select fewer Pages in Meta and connect again.');
    }
}
