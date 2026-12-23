<?php

namespace App\Services\AgentWork\Knowledge;

use App\Models\AgentKnowledgeSource;
use App\Support\Embeddings;
use DomainException;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

final class DocumentReader
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    // Fit a complete CSV record plus its header into one retrieval excerpt.
    private const CSV_LENGTH = 1200;

    /** @return list<string> */
    public function passages(AgentKnowledgeSource $source): array
    {
        $stream = Storage::disk(config('filesystems.private_disk'))->readStream($source->path());
        if (! is_resource($stream)) {
            throw new DomainException('Could not open the document. Upload the file again.');
        }

        try {
            $text = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }

        return $this->extract((string) $source->filename, $text === false ? '' : $text);
    }

    /** @return list<string> */
    public function extract(string $filename, #[\SensitiveParameter] string $text): array
    {
        if ($text === '' || strlen($text) > self::MAX_BYTES) {
            throw new DomainException('Upload a readable file of 5 MB or less.');
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $text = match ($extension) {
            'pdf' => $this->pdf($text),
            'txt', 'md', 'csv' => $text,
            default => throw new DomainException('Upload a PDF, TXT, Markdown or CSV file.'),
        };
        if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8')) {
            throw new DomainException('Export the document as UTF-8 text and upload it again.');
        }

        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text);
        if (mb_strlen($text) > 500_000) {
            throw new DomainException('The document exceeds 500,000 characters. Split it into smaller files.');
        }

        $passages = $extension === 'csv' ? $this->csv($text) : Embeddings::split($text);
        if (! $passages) {
            throw new DomainException('No readable text found. Upload a document with selectable text or add a note.');
        }
        if (count($passages) > 500) {
            throw new DomainException('The document exceeds 500 passages. Split it into smaller files.');
        }

        return array_values($passages);
    }

    private function pdf(string $bytes): string
    {
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(16 * 1024 * 1024);
        try {
            return (new Parser([], $config))->parseContent($bytes)->getText();
        } catch (Throwable) {
            // Decoder errors can contain source bytes.
            throw new DomainException('Upload an unlocked PDF with selectable text or export it as text.');
        }
    }

    /**
     * Repeat the header on every passage so a retrieved price always has its
     * units. Use CSV record boundaries, including quoted, multi-line values.
     *
     * @return list<string>
     */
    private function csv(string $text): array
    {
        $stream = fopen('php://temp', 'w+');
        if (! $stream) {
            throw new DomainException('Could not open this CSV. Try uploading the file again.');
        }

        $header = '';
        $headerLength = $length = 0;
        $current = '';
        $passages = [];
        try {
            fwrite($stream, $text);
            rewind($stream);
            $start = 0;
            while (fgetcsv($stream, escape: '') !== false) {
                $end = ftell($stream);
                $row = trim(substr($text, $start, $end - $start));
                $start = $end;
                if ($row === '') {
                    continue;
                }
                if ($header === '') {
                    $header = $row;
                    $headerLength = $length = mb_strlen($row);

                    continue;
                }
                $rowLength = mb_strlen($row) + 1;
                if ($headerLength + $rowLength > self::CSV_LENGTH) {
                    throw new DomainException('Shorten the CSV header or rows to fit 1,200 characters together.');
                }
                if ($length + $rowLength > self::CSV_LENGTH) {
                    $passages[] = $current;
                    $current = '';
                    $length = $headerLength;
                    if (count($passages) >= 500) {
                        throw new DomainException('The CSV exceeds 500 passages. Split it into smaller files.');
                    }
                }
                $current = ($current ?: $header)."\n".$row;
                $length += $rowLength;
            }
        } finally {
            fclose($stream);
        }
        if ($current !== '') {
            $passages[] = $current;
        }

        return $passages;
    }
}
