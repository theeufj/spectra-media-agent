<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use RuntimeException;
use Throwable;

/** One organic post to the bound Page, optionally with one Creative Studio image. */
final class FacebookPagePost implements ExecutionChannel
{
    public function prepare(Customer $business, array $binding, array $input): array
    {
        $payload = MetaPage::preview($business, $binding, $input, instagram: false);
        $preview = [
            'Status change' => 'Private draft → public Facebook post',
            'Facebook Page' => $payload['name'].' (#'.$payload['page_id'].')',
            'Post text' => $payload['message'],
        ];
        if (isset($payload['image'])) {
            $preview['Creative Studio photo'] = MetaPage::imageLabel($payload['image']);
        }
        $preview['Effect'] = 'Publish as the Page. People can share the post. There is no advertising spend.';
        $preview['Undo'] = 'You can remove the post in Facebook. People may already have seen or copied it.';

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
    {
        [$page, $url] = MetaPage::approved($business, $binding, $payload, instagram: false);
        $id = $payload['page_id'];
        $message = $payload['message'];

        $beforeWrite();
        try {
            if ($url === null) {
                $result = $page->asForm()->post("{$id}/feed", ['message' => $message, 'published' => 'true']);
                $postId = $result->json('id');
            } else {
                $result = $page->asForm()->post("{$id}/photos", ['url' => $url, 'caption' => $message, 'published' => 'true']);
                $postId = $result->json('post_id');
            }
            if (! $result->ok() || ! is_string($postId) || ! preg_match("/^{$id}_[1-9][0-9]{0,24}$/D", $postId)) {
                throw new RuntimeException;
            }
            if ($url !== null) {
                $photoId = $result->json('id');
                if (! MetaPage::validId($photoId)) {
                    throw new RuntimeException;
                }
                $photo = $page->get($photoId, ['fields' => 'id,from,name,page_story_id']);
                if (! $photo->ok() || $photo->json('id') !== $photoId || $photo->json('from.id') !== $id
                    || $photo->json('name') !== $message
                    || ! in_array($photo->json('page_story_id'), [null, $postId, explode('_', $postId)[1]], true)) {
                    throw new RuntimeException;
                }
            }
            $read = $page->get($postId, ['fields' => 'id,from,message,is_published']);
            // Some photo posts carry the caption only on the photo, verified above.
            $postText = $read->json('message');
            if (! $read->ok() || $read->json('id') !== $postId || $read->json('from.id') !== $id
                || (($url === null || $postText !== null) && $postText !== $message) || $read->json('is_published') !== true) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            // Once a write is attempted, never retry or expose a temporary link in an HTTP error.
            throw new RuntimeException('Could not verify publication. Check the Facebook Page before posting again.');
        }

        $what = $url === null ? 'text' : 'photo and caption';

        return ['reference' => $postId, 'summary' => "Facebook confirmed publication of the approved {$what} by Page #{$id}."];
    }
}
