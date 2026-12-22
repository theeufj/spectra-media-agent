<?php

namespace App\Services\Creative;

use App\Services\GeminiService;
use Intervention\Image\Decoders\BinaryImageDecoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use InvalidArgumentException;
use RuntimeException;

class StudioImages
{
    public function __construct(
        private GeminiService $gemini,
        private ImageComposer $composer,
        private GoogleDisplayBannerRenderer $banners,
    ) {}

    /** @return array<string, array{label: string, width: int, height: int, ratio: string}> */
    public static function formats(): array
    {
        // Generate at the closest supported aspect ratio, then crop to exact placement dimensions on export.
        return [
            'square' => ['label' => 'Square', 'width' => 1080, 'height' => 1080, 'ratio' => '1:1'],
            'portrait' => ['label' => 'Portrait', 'width' => 1080, 'height' => 1350, 'ratio' => '4:5'],
            'story' => ['label' => 'Story', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16'],
            'landscape' => ['label' => 'Landscape', 'width' => 1200, 'height' => 628, 'ratio' => '16:9'],
            'display' => ['label' => 'Google Display', 'width' => 300, 'height' => 250, 'ratio' => '5:4'],
            'linkedin' => ['label' => 'LinkedIn', 'width' => 1200, 'height' => 627, 'ratio' => '16:9'],
        ];
    }

    /** @param list<string> $references Raw image bytes, including the source when editing. */
    public function generate(int $customerId, string $prompt, string $ratio, array $references = []): string
    {
        if (trim($prompt) === '' || ! in_array($ratio, array_column(self::formats(), 'ratio'), true)) {
            throw new InvalidArgumentException('Supply a creative brief and a supported format.');
        }

        $model = config('ai.models.studio_image');
        if (! is_string($model) || trim($model) === '') {
            throw new RuntimeException('The Creative Studio image model is unavailable.');
        }

        // Bound authentication, shared pacing and generation within the 120-second queue job.
        $context = [
            'customer_id' => $customerId,
            'task_type' => 'creative',
            'operation' => $references ? 'studio_refine' : 'studio_generate',
            'private_input' => true,
            'image_max_wait_seconds' => 20,
            'image_timeout_seconds' => 85,
        ];
        $parts = [];
        foreach ($references as $bytes) {
            $image = $this->read($bytes);
            $png = $image->origin()->mediaType() === 'image/png';
            $image->scaleDown(1024, 1024);
            $encoded = (string) ($png ? $image->toPng() : $image->toJpeg(90));
            // Keep the transparent logo below GeminiService's shared JPEG recompression threshold.
            while ($png && strlen($encoded) >= 300_000 && max($image->width(), $image->height()) > 240) {
                $edge = (int) (max($image->width(), $image->height()) * 0.75);
                $encoded = (string) $image->scaleDown($edge, $edge)->toPng();
            }
            $parts[] = [
                'mime_type' => $png ? 'image/png' : 'image/jpeg',
                'data' => base64_encode($encoded),
            ];
        }
        $result = $parts
            ? $this->gemini->refineImage($prompt, $parts, $model, '1K', $context, $ratio)
            : $this->gemini->generateImage($prompt, $model, '1K', $context, $ratio);

        $bytes = is_string($result['data'] ?? null) ? base64_decode($result['data'], true) : false;
        if ($bytes === false) {
            throw new RuntimeException('No image was returned. Try again or revise your brief.');
        }
        try {
            return $this->normalise($bytes);
        } catch (InvalidArgumentException) {
            throw new RuntimeException('The generated image could not be decoded. Please try again.');
        }
    }

    public function normalise(string $bytes): string
    {
        return (string) $this->read($bytes)->scaleDown(2048, 2048)->toJpeg(94);
    }

    public function normaliseLogo(string $bytes): string
    {
        return (string) $this->read($bytes)->scaleDown(1024, 1024)->toPng();
    }

    public function thumbnail(string $bytes): string
    {
        return (string) $this->read($bytes)->scaleDown(440, 440)->toJpeg(82);
    }

    /** @param array{overlay?: bool, headline?: string, brand?: string, cta?: string, colour?: string} $copy */
    public function export(string $bytes, string $format, array $copy): string
    {
        $target = self::formats()[$format] ?? throw new InvalidArgumentException('Choose a supported export format.');
        if (! ($copy['overlay'] ?? false)) {
            return (string) $this->read($bytes)->cover($target['width'], $target['height'])->toJpeg(92);
        }

        $headline = trim($copy['headline'] ?? '');
        $brand = trim($copy['brand'] ?? '');
        $cta = trim($copy['cta'] ?? '');
        $colour = $copy['colour'] ?? '#16324f';
        if ($headline === '' || $brand === '' || $cta === '' || ! preg_match('/^#[0-9a-f]{6}$/iD', $colour)) {
            throw new InvalidArgumentException('Supply a headline, brand, call to action and six-digit hex colour.');
        }
        if ($format === 'display') {
            return $this->banners->render($bytes, '300x250', $brand, $headline, $cta, $colour);
        }

        $image = $this->read($bytes)->cover($target['width'], $target['height']);
        try {
            $this->composer->compose($image, 'statement', $headline, $brand, null, $cta, $colour);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('This copy could not be fitted. Shorten the headline, brand or call to action.');
        }

        return (string) $image->toJpeg(92);
    }

    private function read(string $bytes): ImageInterface
    {
        // Check pixel count before GD allocates a raster. Never interpret user input as a path or data URI.
        $info = strlen($bytes) <= 10 * 1024 * 1024 ? @getimagesizefromstring($bytes) : false;
        if (! $info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 20_000_000
            || max($info[0], $info[1]) > 10_000
            || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new InvalidArgumentException('Supply a JPEG, PNG or WebP up to 10 MB, 20 megapixels and 10,000 pixels per side.');
        }
        try {
            return ImageManager::gd(strip: true, decodeAnimation: false)->read($bytes, BinaryImageDecoder::class);
        } catch (\Throwable) {
            throw new InvalidArgumentException('The supplied image could not be decoded.');
        }
    }
}
