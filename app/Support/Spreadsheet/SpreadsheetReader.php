<?php

namespace App\Support\Spreadsheet;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of a CSV or XLSX file into rows of strings. Deliberately small: no formulas, styles or
 * multiple sheets, and no external library. XLSX parts are read with external entities and network access disabled,
 * and their uncompressed size is limited, so a crafted file cannot read local files or exhaust memory.
 */
class SpreadsheetReader
{
    private const MAX_PART_BYTES = 50 * 1024 * 1024;

    /**
     * @return list<list<string>>
     */
    public static function read(string $path, string $format, int $maxRows): array
    {
        return match ($format) {
            'csv' => self::csv($path, $maxRows),
            'xlsx' => self::xlsx($path, $maxRows),
            default => throw new RuntimeException('Unsupported file format.'),
        };
    }

    /**
     * @return list<list<string>>
     */
    private static function csv(string $path, int $maxRows): array
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('The file could not be read.');
        }

        $first = (string) fgets($handle);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        rewind($handle);

        // Phase 14.1: skip a UTF-8 byte-order mark before parsing, so a quoted first cell ("Name, with comma" or any
        // text with a space, as Excel and PHP write it) is read without its quotes.
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $rows = [];

        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if (count($rows) > $maxRows) {
                break;
            }

            $rows[] = array_map(fn ($cell) => self::clean((string) $cell), $row);
        }

        fclose($handle);

        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]) ?? $rows[0][0];
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private static function xlsx(string $path, int $maxRows): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The file is not a valid Excel workbook.');
        }

        try {
            $strings = self::sharedStrings($zip);
            $sheet = self::part($zip, self::firstSheetPath($zip));
        } finally {
            $zip->close();
        }

        $xml = new XMLReader;
        $xml->XML($sheet, null, LIBXML_NONET | LIBXML_COMPACT);
        $rows = [];
        $row = null;
        $column = 0;
        $type = null;
        $value = '';

        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'row') {
                // Excel leaves empty rows out of the file; keep their places so row numbers match the sheet.
                $rows = array_pad($rows, max(0, min((int) $xml->getAttribute('r') - 1, $maxRows + 1)), []);
                $row = [];
                $column = 0;

                if ($xml->isEmptyElement) {
                    $rows[] = [];
                    $row = null;
                }
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'c' && $row !== null) {
                $ref = (string) $xml->getAttribute('r');
                $column = $ref !== '' ? self::columnIndex($ref) : $column;
                $type = $xml->getAttribute('t');
                $value = '';

                if ($xml->isEmptyElement) {
                    $column++;
                }
            } elseif ($xml->nodeType === XMLReader::ELEMENT && in_array($xml->localName, ['v', 't'], true) && $row !== null) {
                $value .= $xml->readString();
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'c' && $row !== null) {
                $cell = match ($type) {
                    's' => $strings[(int) $value] ?? '',
                    'b' => $value === '1' ? 'TRUE' : 'FALSE',
                    default => $value,
                };
                $row = array_pad($row, $column, '');
                $row[$column] = self::clean($cell);
                $column++;
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row' && $row !== null) {
                $rows[] = $row;
                $row = null;

                if (count($rows) > $maxRows) {
                    break;
                }
            }
        }

        $xml->close();

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $xml = new XMLReader;
        $xml->XML(self::part($zip, 'xl/sharedStrings.xml'), null, LIBXML_NONET | LIBXML_COMPACT);
        $strings = [];
        $current = null;

        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $current = '';
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 't' && $current !== null) {
                $current .= $xml->readString();
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'si') {
                $strings[] = (string) $current;
                $current = null;
            }
        }

        $xml->close();

        return $strings;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name) === 1) {
                return $name;
            }
        }

        throw new RuntimeException('The workbook has no worksheet.');
    }

    private static function part(ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);

        if ($stat === false || $stat['size'] > self::MAX_PART_BYTES) {
            throw new RuntimeException('The workbook is too large or damaged.');
        }

        $content = $zip->getFromName($name);

        if ($content === false || preg_match('/<!DOCTYPE|<!ENTITY/i', $content) === 1) {
            throw new RuntimeException('The workbook could not be read.');
        }

        return $content;
    }

    private static function columnIndex(string $reference): int
    {
        $letters = preg_replace('/\d+/', '', strtoupper($reference)) ?? 'A';
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private static function clean(string $value): string
    {
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');

        return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '');
    }
}
