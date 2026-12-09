<?php

namespace App\Modules\DataImport\Infrastructure\Files;

use App\Modules\DataImport\Application\Contracts\ImportFileReader;
use App\Modules\DataImport\Domain\InvalidImport;
use DOMDocument;
use DOMXPath;
use ZipArchive;

final class DelimitedSpreadsheetReader implements ImportFileReader
{
    public function read(string $filename, string $bytes): array
    {
        if (strlen($bytes) > 524288 || $bytes === '') {
            throw new InvalidImport('Use a non-empty file up to 512 KiB.');
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $matrix = match ($extension) {
            'csv' => $this->csv($bytes),'xlsx' => $this->xlsx($bytes),default => throw new InvalidImport('Only UTF-8 CSV and XLSX files are supported.')
        };
        if (count($matrix) < 2) {
            throw new InvalidImport('A header and at least one data row are required.');
        }$columns = array_map(fn ($v) => trim((string) $v), $matrix[array_key_first($matrix)]);
        unset($matrix[array_key_first($matrix)]);
        $columns[0] = preg_replace('/^\xEF\xBB\xBF/', '', $columns[0]) ?? $columns[0];
        if (count(array_filter($columns, fn ($c) => mb_strlen($c) > 120)) > 0 || count($columns) > 64 || count(array_unique($columns)) !== count($columns) || in_array('', $columns, true)) {
            throw new InvalidImport('Use at most 64 distinct non-empty headers.');
        }
        $rows = [];
        $rowNumbers = [];
        foreach ($matrix as $line => $values) {
            if (count($values) > count($columns)) {
                throw new InvalidImport('A row has more cells than the header.');
            }$values = array_pad($values, count($columns), '');
            if (implode('', $values) === '') {
                continue;
            }$row = array_combine($columns, $values);
            foreach ($row as $v) {
                if (strlen($v) > 2048 || ! mb_check_encoding($v, 'UTF-8') || str_contains($v, "\0")) {
                    throw new InvalidImport('Cells must be UTF-8 text with at most 2048 bytes.');
                }
            }$rows[] = $row;
            $rowNumbers[] = $line + 1;
            if (count($rows) > 1000) {
                throw new InvalidImport('Use at most 1000 data rows per file.');
            }
        }
        if ($rows === []) {
            throw new InvalidImport('The file contains no data rows.');
        }

        return ['columns' => $columns, 'rows' => $rows, 'row_numbers' => $rowNumbers];
    }

    /** @return array<int,list<string>> */
    private function csv(string $bytes): array
    {
        if (! mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            throw new InvalidImport('CSV must use UTF-8.');
        }$first = strtok($bytes, "\r\n");
        $delimiter = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : ',';
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new InvalidImport('Cannot read file.');
        }try {
            fwrite($stream, $bytes);
            rewind($stream);
            $out = [];
            $line = 1;
            $offset = 0;
            while (($r = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                if (count($out) > 1000) {
                    throw new InvalidImport('Use at most 1000 data rows.');
                }$out[$line - 1] = array_map(fn ($v) => (string) $v, $r);
                $position = ftell($stream);
                if ($position !== false) {
                    $line += substr_count(substr($bytes, $offset, $position - $offset), "\n");
                    $offset = $position;
                }
            }

            return $out;
        } finally {
            fclose($stream);
        }
    }

    private function xml(string $xml): DOMDocument
    {
        if (strlen($xml) > 3145728 || str_contains($xml, "\0") || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) || ! mb_check_encoding($xml, 'UTF-8')) {
            throw new InvalidImport('Unsafe or unsupported XML in spreadsheet.');
        }
        $old = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument;
            if (! $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new InvalidImport('Malformed spreadsheet XML.');
            }

            return $doc;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    /** @return array<int,list<string>> */
    private function xlsx(string $bytes): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'bacurim-import-');
        if ($temp === false) {
            throw new InvalidImport('Cannot read spreadsheet.');
        }$zip = new ZipArchive;
        $opened = false;
        try {
            file_put_contents($temp, $bytes);
            if ($zip->open($temp) !== true) {
                throw new InvalidImport('Invalid XLSX container.');
            }
            $opened = true;
            if ($zip->numFiles > 300) {
                throw new InvalidImport('Spreadsheet has too many parts.');
            }$size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (preg_match('/vbaproject|macrosheet|activex/i', (string) ($stat['name'] ?? ''))) {
                    throw new InvalidImport('Active spreadsheet content is not supported.');
                }
                $size += (int) ($stat['size'] ?? 0);
                if ($size > 10485760) {
                    throw new InvalidImport('Spreadsheet expands beyond 10 MiB.');
                }
            }
            $read = function (string $part) use ($zip): string {
                $xml = $zip->getFromName($part);
                if ($xml === false) {
                    throw new InvalidImport('Spreadsheet part missing.');
                }

                return $xml;
            };
            $workbook = $this->xml($read('xl/workbook.xml'));
            $sheets = (new DOMXPath($workbook))->query('//*[local-name()="sheets"]/*[local-name()="sheet"]');
            $sheet = $sheets === false ? null : $sheets->item(0);
            if (! $sheet instanceof \DOMElement) {
                throw new InvalidImport('Worksheet missing.');
            }$relation = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if ($relation === '') {
                $relation = $sheet->getAttributeNS('http://purl.oclc.org/ooxml/officeDocument/relationships', 'id');
            }
            $rels = $this->xml($read('xl/_rels/workbook.xml.rels'));
            $target = null;
            foreach ($rels->getElementsByTagNameNS('*', 'Relationship') as $rel) {
                if ($rel->getAttribute('Id') === $relation && $rel->getAttribute('TargetMode') !== 'External') {
                    $target = $rel->getAttribute('Target');
                }
            }
            if ($target === null) {
                throw new InvalidImport('Worksheet relationship missing.');
            }$target = ltrim($target, '/');
            $path = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            if (! preg_match('~^xl/worksheets/[a-zA-Z0-9_.-]+\.xml$~D', $path)) {
                throw new InvalidImport('Unsupported worksheet path.');
            }
            $shared = [];
            $strings = $zip->getFromName('xl/sharedStrings.xml');
            if ($strings !== false) {
                $xml = $this->xml($strings);
                foreach ($xml->getElementsByTagNameNS('*', 'si') as $item) {
                    $value = '';
                    foreach ($item->getElementsByTagNameNS('*', 't') as $text) {
                        $value .= $text->textContent;
                    }$shared[] = $value;
                }
            }
            $sheetXml = $this->xml($read($path));
            if ($sheetXml->getElementsByTagNameNS('*', 'f')->length > 0) {
                throw new InvalidImport('Formulas are not imported; replace them with explicit values.');
            }$matrix = [];
            foreach ($sheetXml->getElementsByTagNameNS('*', 'row') as $row) {
                if (count($matrix) > 1000) {
                    throw new InvalidImport('Use at most 1000 data rows.');
                }$values = [];
                foreach ($row->getElementsByTagNameNS('*', 'c') as $cell) {
                    $ref = $cell->getAttribute('r');
                    if (! preg_match('/^([A-Z]{1,2})[0-9]+$/D', $ref, $match)) {
                        throw new InvalidImport('Invalid cell address.');
                    }$index = 0;
                    foreach (str_split($match[1]) as $ch) {
                        $index = $index * 26 + ord($ch) - 64;
                    }$index--;
                    if ($index >= 64) {
                        throw new InvalidImport('Use at most 64 columns.');
                    }$node = $cell->getElementsByTagNameNS('*', 'v')->item(0);
                    $v = $node === null ? '' : $node->textContent;
                    $type = $cell->getAttribute('t');
                    if ($type === 's') {
                        $v = $shared[(int) $v] ?? throw new InvalidImport('Invalid shared string reference.');
                    } elseif ($type === 'inlineStr') {
                        $v = '';
                        foreach ($cell->getElementsByTagNameNS('*', 't') as $text) {
                            $v .= $text->textContent;
                        }
                    } elseif (in_array($type, ['e', 'b'], true)) {
                        throw new InvalidImport('Error and boolean cells require explicit correction.');
                    }$values[$index] = $v;
                }
                if ($values === []) {
                    continue;
                }$padded = array_fill(0, max(array_keys($values)) + 1, '');
                foreach ($values as $i => $v) {
                    $padded[$i] = $v;
                }$rowNumber = $row->getAttribute('r');
                if (! ctype_digit($rowNumber) || (int) $rowNumber < 1 || isset($matrix[(int) $rowNumber - 1])) {
                    throw new InvalidImport('Invalid worksheet row number.');
                } $matrix[(int) $rowNumber - 1] = $padded;
            }

            return $matrix;
        } finally {
            if ($opened) {
                $zip->close();
            }unlink($temp);
        }
    }
}
