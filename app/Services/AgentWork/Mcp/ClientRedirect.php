<?php

namespace App\Services\AgentWork\Mcp;

/**
 * Registration is public. Identify the recipient by where the code will go,
 * never by the caller's choice of name, logo, or supplied metadata URL.
 */
final class ClientRedirect
{
    // VS Code registers all four destinations together. Only this exact set
    // may span hosts. Consent still shows the actual destination as unverified.
    // https://github.com/microsoft/vscode/blob/main/src/vs/base/common/oauth.ts
    private const EDITOR_REDIRECTS = [
        'https://insiders.vscode.dev/redirect', 'https://vscode.dev/redirect',
        'http://127.0.0.1/', 'http://127.0.0.1:33418/',
    ];

    public static function registrationName(mixed $uris): ?string
    {
        if (! is_array($uris) || ! array_is_list($uris) || ! $uris || count($uris) > 8) {
            return null;
        }

        if (count($uris) === count(self::EDITOR_REDIRECTS)
            && array_all(self::EDITOR_REDIRECTS, fn (string $url) => in_array($url, $uris, true))) {
            return 'vscode.dev / 127.0.0.1';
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
