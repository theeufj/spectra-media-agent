<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use Laravel\Nightwatch\Records\Request;
use SensitiveParameter;

/** Keep OAuth codes, searches, file selections, knowledge and enquiries out of diagnostic records. */
final class CloudPrivacy
{
    public static function redactedPath(#[SensitiveParameter] string $url): ?string
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));

        return match (true) {
            rtrim($path, '/') === '/book-a-consultation' => '/book-a-consultation',
            str_starts_with($path, '/admin/agents/consultations') => '/admin/agents/consultations',
            str_contains($path, '/auth/publishing/') => '/auth/publishing/[redacted]/callback',
            str_contains($path, '/agents/content') => '/businesses/[redacted]/agents/content',
            str_contains($path, '/agent-post-image.jpg') => '/agent-post-image.jpg',
            str_contains($path, '/auth/agents/ads/') => '/auth/agents/ads/[redacted]/callback',
            str_contains($path, '/agents/ads/') => '/businesses/[redacted]/agents/ads',
            str_contains($path, '/auth/google/callback') => '/auth/google/callback',
            str_contains($path, '/agents/google/') => '/businesses/[redacted]/agents/google',
            str_contains($path, '/auth/knowledge/') => '/auth/knowledge/[redacted]/callback',
            str_contains($path, '/agents/knowledge') => '/businesses/[redacted]/agents/knowledge',
            default => null,
        };
    }

    public static function redactRequest(#[SensitiveParameter] Request $record): void
    {
        $path = self::redactedPath($record->url);
        if ($path !== null) {
            $record->url = $path;
            $record->payload->replace([]);
            $record->files->replace([]);
        }
        if ($path !== null || self::redactedPath((string) $record->headers->get('referer')) !== null) {
            $record->headers->remove('referer');
        }
    }
}
