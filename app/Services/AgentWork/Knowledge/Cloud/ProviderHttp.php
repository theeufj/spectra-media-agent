<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Nightwatch\Facades\Nightwatch;
use SensitiveParameter;
use Throwable;

/** Bound transfers, never follow redirects with credentials, and keep signed URLs out of telemetry. */
final class ProviderHttp
{
    private const LIMIT = 5 * 1024 * 1024;

    private const TOO_LARGE = 'Choose a smaller document. The download limit is 5 MB.';

    public static function get(#[SensitiveParameter] string $url, #[SensitiveParameter] ?string $token = null, #[SensitiveParameter] array $query = [], #[SensitiveParameter] array $headers = []): Response
    {
        return self::request($url, $token, $headers, 'GET', $query ? ['query' => $query] : []);
    }

    public static function post(#[SensitiveParameter] string $url, #[SensitiveParameter] array $data, #[SensitiveParameter] ?string $token = null, #[SensitiveParameter] array $headers = [], bool $form = false): Response
    {
        return self::request($url, $token, $headers, 'POST', [$form ? 'form_params' : 'json' => $data]);
    }

    private static function request(#[SensitiveParameter] string $url, #[SensitiveParameter] ?string $token, #[SensitiveParameter] array $headers, string $method, #[SensitiveParameter] array $options): Response
    {
        $oversize = false;
        $limit = static function ($size) use (&$oversize) {
            if ($size > self::LIMIT) {
                $oversize = true;
                throw new CloudFailure(self::TOO_LARGE);
            }
        };
        try {
            $http = Http::withHeaders(['Accept-Encoding' => 'identity'] + $headers)
                ->withoutRedirecting()->timeout(15)->connectTimeout(4)->withOptions([
                    'decode_content' => false,
                    'on_headers' => static fn ($response) => $limit((int) $response->getHeaderLine('Content-Length')),
                    'progress' => static fn ($total, $read) => $limit($read),
                ]);
            if (isset($options['form_params'])) {
                $http->asForm();
            }
            if ($token !== null) {
                $http->withToken($token);
            }
            $response = Nightwatch::ignore(fn () => $http->send($method, $url, $options));
            $limit($response->toPsrResponse()->getBody()->getSize() ?? 0);

            return $response;
        } catch (Throwable) {
            // Client errors may contain authorization codes, document URLs or signed download links.
            throw new CloudFailure($oversize ? self::TOO_LARGE : 'The cloud service could not be reached. Please try again.');
        }
    }

    public static function json(#[SensitiveParameter] Response $response): array
    {
        $json = json_decode(self::bytes($response), true);
        if (! is_array($json)) {
            throw new CloudFailure('The cloud service returned an unreadable response. Please try again.');
        }

        return $json;
    }

    public static function bytes(#[SensitiveParameter] Response $response): string
    {
        if (in_array($response->status(), [401, 403, 404, 410], true)) {
            throw new CloudFailure('Access to this item was lost. Check the sharing settings or reconnect the service.', true);
        }
        if (! $response->ok()) {
            throw new CloudFailure('The cloud service could not complete this request. Please try again later.');
        }
        $bytes = $response->body();
        if (strlen($bytes) > self::LIMIT) {
            throw new CloudFailure(self::TOO_LARGE);
        }
        if (is_numeric($length = $response->header('Content-Length')) && (int) $length !== strlen($bytes)) {
            throw new CloudFailure('The download was incomplete. Please try again.');
        }

        return $bytes;
    }
}
