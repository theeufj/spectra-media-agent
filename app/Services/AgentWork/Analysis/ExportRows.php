<?php

namespace App\Services\AgentWork\Analysis;

use Illuminate\Validation\ValidationException;

/** Single-line records only. Preserve physical line numbers for the owner's follow-up. */
final class ExportRows
{
    /** @return array<int, list<string>> */
    public static function read(string $field, string $csv, array $header, int $limit): array
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", trim($csv)));
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $lines[0]);
        if (self::columns(strtolower($first)) !== $header) {
            throw ValidationException::withMessages([$field => 'Start with the header '.implode(',', $header).'.']);
        }

        unset($lines[0]);
        $rows = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (count($rows) >= $limit) {
                throw ValidationException::withMessages([$field => "Use at most {$limit} data rows."]);
            }
            $number = $index + 1;
            $columns = self::columns($line);
            if (count($columns) !== count($header) || in_array('', $columns, true)) {
                throw ValidationException::withMessages([$field => "Check the columns and missing values on line {$number}."]);
            }
            $rows[$number] = $columns;
        }

        if (! $rows) {
            throw ValidationException::withMessages([$field => 'Include at least one data row after the header.']);
        }

        return $rows;
    }

    /** @return list<string> */
    private static function columns(string $line): array
    {
        return array_map(static fn ($value) => trim((string) $value), str_getcsv($line, escape: ''));
    }
}
