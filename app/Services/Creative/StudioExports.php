<?php

namespace App\Services\Creative;

use RuntimeException;
use ZipArchive;

final readonly class StudioExports
{
    public function __construct(private StudioImages $images) {}

    public function pack(string $bytes, array $overlay, array $copy): string
    {
        $path = tempnam(sys_get_temp_dir(), 'studio-');
        if ($path === false) {
            throw new RuntimeException('Could not prepare the export.');
        }
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the export.');
            }
            try {
                $zip->addFromString('original.jpg', $bytes);
                foreach (StudioImages::formats() as $key => $format) {
                    $zip->addFromString("{$key}-{$format['width']}x{$format['height']}.jpg", $this->images->export($bytes, $key, $overlay));
                }
                $text = $overlay['overlay'] ? [$overlay['brand'], $overlay['headline'], $overlay['cta'], ''] : [];
                foreach (['headlines', 'descriptions', 'directions'] as $section) {
                    if ($copy[$section]) {
                        $text[] = ucfirst($section);
                        $text = [...$text, ...$copy[$section], ''];
                    }
                }
                if ($text) {
                    $zip->addFromString('ad-copy.txt', implode("\n", $text));
                }
            } finally {
                $closed = $zip->close();
            }
            if (! $closed || ! ($result = file_get_contents($path))) {
                throw new RuntimeException('Could not complete the export.');
            }

            return $result;
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }
}
