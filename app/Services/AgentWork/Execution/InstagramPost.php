<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/** One organic photo on a professional Instagram account linked to the verified Facebook Page. */
final class InstagramPost implements ExecutionChannel
{
    public function prepare(Customer $business, array $binding, array $input): array
    {
        $payload = MetaPage::preview($business, $binding, $input, instagram: true);
        $preview = [
            'Status change' => 'Private draft → public Instagram feed post',
            'Instagram account' => '@'.$payload['username'].' (#'.$payload['instagram_id'].')',
            'Linked Facebook Page' => $payload['name'].' (#'.$payload['page_id'].')',
            'Creative Studio photo' => MetaPage::imageLabel($payload['image']),
            'Caption' => $payload['message'],
            'Effect' => 'Publish one photo to the Instagram feed. People mentioned in the caption may receive a notification. There is no advertising spend.',
            'Undo' => 'You can delete the post in Instagram. People may already have seen or copied it.',
        ];

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
    {
        [$page, $url] = MetaPage::approved($business, $binding, $payload, instagram: true);
        $id = $payload['instagram_id'];
        $caption = $payload['message'];

        $beforeWrite();
        // A container stages a private image. It cannot publish itself. Only FINISHED can advance.
        try {
            $created = $page->asForm()->post("{$id}/media", ['image_url' => $url, 'caption' => $caption]);
            $container = $created->json('id');
            if (! $created->ok() || ! MetaPage::validId($container)) {
                throw new RuntimeException;
            }
            Sleep::for(4)->seconds();
            $status = $page->get($container, ['fields' => 'id,status_code']);
            if (! $status->ok() || $status->json('id') !== $container) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new ExecutionBlocked('Instagram could not prepare or confirm this photo. No publication was requested.');
        }
        if ($status->json('status_code') === 'PUBLISHED') {
            throw new RuntimeException('Instagram reports an existing publication. Check the feed before posting again.');
        }
        if ($status->json('status_code') !== 'FINISHED') {
            throw new ExecutionBlocked('Instagram did not finish processing this photo. No publication was requested. Review a new preview to try again.');
        }

        $beforeWrite();
        try {
            $published = $page->asForm()->post("{$id}/media_publish", ['creation_id' => $container]);
            $media = $published->json('id');
            if (! $published->ok() || ! MetaPage::validId($media) || $published->json('config_issue') !== null) {
                throw new RuntimeException;
            }
            $read = $page->get($media, ['fields' => 'id,owner,caption,media_type,media_product_type']);
            if (! $read->ok() || $read->json('id') !== $media || $read->json('owner.id') !== $id
                || $read->json('media_type') !== 'IMAGE' || $read->json('media_product_type') !== 'FEED'
                || $read->json('caption') !== $caption) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new RuntimeException('Could not verify publication. Check the Instagram account before posting again.');
        }

        return ['reference' => $media, 'summary' => "Instagram confirmed account #{$id} published the approved photo and caption to its feed."];
    }
}
