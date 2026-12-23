<?php

namespace App\Services\AgentWork\Mcp;

/**
 * Registration is public. Identify the recipient by where the code will go,
 * never by the caller's choice of name, logo, or supplied metadata URL.
 */
final class ClientRedirect
{
    public static function registrationName(mixed $uris): ?string
    {
        if (! is_array($uris) || ! array_is_list($uris) || ! $uris || count($uris) > 8) {
            return null;
        }

        // A client has one recipient. Do not let an unrelated destination
        // share a registration with a trusted callback.
        $name = self::name($uris[0]);
        foreach ($uris as $uri) {
            if (! $name || self::name($uri) !== $name) {
                return null;
            }
        }

        return $name;
    }

    public static function name(mixed $uri): ?string
    {
        if (! is_string($uri) || strlen($uri) > 2048 || ! filter_var($uri, FILTER_VALIDATE_URL)
            || preg_match('/[^!-~]|[\\\\*?#]/', $uri)) {
            return null;
        }

        $parts = parse_url($uri);
        if (! isset($parts['host'], $parts['scheme']) || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 1) < 1) {
            return null;
        }

        $host = strtolower($parts['host']);
        if (in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            return in_array($parts['scheme'], ['http', 'https'], true) ? $host : null;
        }
        if ($parts['scheme'] !== 'https' || ! str_contains($host, '.') || str_ends_with($host, '.')
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return match ($host) {
            'claude.ai' => $uri === 'https://claude.ai/api/mcp/auth_callback' ? 'Claude' : null,
            'chatgpt.com' => preg_match('~^https://chatgpt\.com/(?:connector_platform_oauth_redirect|connector/oauth/[A-Za-z0-9_-]+)$~D', $uri) ? 'ChatGPT' : null,
            default => $host,
        };
    }
}
