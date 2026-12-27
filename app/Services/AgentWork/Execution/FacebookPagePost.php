<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** One public, text-only post to the business's bound Page. No ad creation or boosting. */
final class FacebookPagePost implements ExecutionChannel
{
    public function prepare(Customer $business, array $binding, array $input): array
    {
        if (array_keys($input) !== ['message']) {
            throw new ExecutionBlocked('Provide only the text to publish on the connected Page.');
        }
        [$payload] = $this->preflight($business, $binding, $input['message']);
        $preview = [
            'Facebook Page' => $payload['name'].' (#'.$payload['page_id'].')',
            'Post text' => $payload['message'],
            'Effect' => 'Publish this text immediately as the Page. People can share it. There is no advertising spend.',
            'Undo' => 'You can remove the post in Facebook. People may already have seen or copied it.',
        ];

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, array $binding, array $payload): array
    {
        [$current, $page] = $this->preflight($business, $binding, $payload['message'] ?? null);
        ksort($payload);
        ksort($current);
        if ($payload !== $current) {
            throw new ExecutionBlocked('The Facebook Page or post changed. Request a new preview.');
        }
        $id = $current['page_id'];
        $message = $current['message'];

        try {
            $result = $page->asForm()->post("{$id}/feed", ['message' => $message, 'published' => 'true']);
            $postId = $result->json('id');
            if (! $result->ok() || ! is_string($postId) || ! preg_match("/^{$id}_[1-9][0-9]{0,24}$/D", $postId)) {
                throw new RuntimeException;
            }
            $read = $page->get($postId, ['fields' => 'id,from,message,is_published']);
            if (! $read->ok() || $read->json('id') !== $postId || $read->json('from.id') !== $id
                || $read->json('message') !== $message || $read->json('is_published') !== true) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            // The request may have succeeded. Never retry a write or retain an HTTP error with credentials.
            throw new RuntimeException('Could not verify publication. Check the Facebook Page before posting again.');
        }

        return ['reference' => $postId, 'summary' => "Facebook confirmed the approved text was published by Page #{$id}."];
    }

    /** @return array{array, PendingRequest} */
    private function preflight(Customer $business, array $binding, mixed $message): array
    {
        $version = config('services.facebook.graph_version');
        $systemToken = config('services.facebook.system_user_token');
        $id = $binding['page_id'] ?? null;
        $known = (string) $business->facebook_page_id;
        if (! is_string($id) || ! preg_match('/^[1-9][0-9]{0,24}$/D', $id)
            || (ctype_digit($known) && $known !== $id)
            || ! is_string($version) || ! preg_match('/^v[1-9][0-9]{0,2}\.[0-9]$/D', $version)
            || ! is_string($systemToken) || trim($systemToken) === '') {
            throw new ExecutionBlocked('Check the assigned Facebook Page and platform publishing access.');
        }

        if (! is_string($message) || ! mb_check_encoding($message, 'UTF-8') || mb_strlen($message) > 2000
            || trim($message) !== $message || ! preg_match('/[^\p{Z}\p{C}\s]/u', $message)
            || preg_match('/[\x00-\x09\x0B-\x1F\x7F-\x9F\x{202A}-\x{202E}\x{2066}-\x{2069}<>]|@\[|:\/\/|www\.|[\p{L}\p{N}]\.(?:\p{L}{2,}|xn--|\d+\.\d+\.\d+)/iu', $message)) {
            throw new ExecutionBlocked('Enter up to 2,000 characters of plain post text without links, markup or surrounding spaces.');
        }

        try {
            // The system user is managed centrally. Only a Page token may publish as this Page.
            $response = $this->graph($version, $systemToken)->get($id, ['fields' => 'id,name,is_published,access_token']);
            $token = $response->json('access_token');
            $name = $response->json('name');
            if (! $response->ok() || $response->json('id') !== $id || $response->json('is_published') !== true
                || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 300
                || ! is_string($token) || trim($token) === '') {
                throw new RuntimeException;
            }
            $page = $this->graph($version, $token);
            $identity = $page->get('me', ['fields' => 'id']);
            if (! $identity->ok() || $identity->json('id') !== $id) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new ExecutionBlocked('Could not confirm access to the published Facebook Page. Check Page permissions.');
        }

        $snapshot = hash('sha256', json_encode([$business->getKey(), $version, $id, $name, $message], JSON_THROW_ON_ERROR));

        return [['page_id' => $id, 'name' => $name, 'message' => $message, 'snapshot' => $snapshot], $page];
    }

    private function graph(string $version, #[\SensitiveParameter] string $token): PendingRequest
    {
        return Http::baseUrl("https://graph.facebook.com/{$version}")->withToken($token)
            ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }
}
