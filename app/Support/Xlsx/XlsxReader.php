<?php

namespace App\Support\Xlsx;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * A small .xlsx reader (no extra package): returns every sheet as rows of cell text.
 * Reads values only — formulas give their cached result, styles are ignored.
 * Guards against zip bombs by capping uncompressed size and row count.
 */
class XlsxReader
{
    private const MAX_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;

    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @return array<string, list<list<string|null>>> sheet name => rows (row 1 first), cells by column index
     *
     * @throws RuntimeException when the file is not a readable workbook
     */
    public function read(string $path, int $maxRows = 5000): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('not_a_workbook');
        }

        try {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            }

            if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                throw new RuntimeException('workbook_too_large');
            }

            $workbook = $this->xml($zip, 'xl/workbook.xml') ?? throw new RuntimeException('not_a_workbook');
            $targets = $this->relationshipTargets($zip);
            $strings = $this->sharedStrings($zip);
            $sheets = [];

            $workbook->registerXPathNamespace('m', self::MAIN_NS);
            foreach ($workbook->xpath('//m:sheets/m:sheet') ?: [] as $sheet) {
                $name = trim((string) $sheet['name']);
                $id = (string) $sheet->attributes(self::REL_NS)['id'];
                $target = $targets[$id] ?? null;

                if ($target === null) {
                    continue;
                }

                $xml = $this->xml($zip, $target);
                $sheets[$name] = $xml === null ? [] : $this->rows($xml, $strings, $maxRows);
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, string> relationship id => zip path
     */
    private function relationshipTargets(ZipArchive $zip): array
    {
        $rels = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $targets = [];

        foreach ($rels?->children() ?? [] as $rel) {
            $target = ltrim((string) $rel['Target'], '/');
            $targets[(string) $rel['Id']] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }

        return $targets;
    }

    /**
     * @return list<string>
     */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $this->xml($zip, 'xl/sharedStrings.xml');
        $strings = [];

        foreach ($xml?->children() ?? [] as $item) {
            $strings[] = $this->text($item);
        }

        return $strings;
    }

    /**
     * @param  list<string>  $strings
     * @return list<list<string|null>>
     */
    private function rows(SimpleXMLElement $sheet, array $strings, int $maxRows): array
    {
        $rows = [];

        foreach ($sheet->sheetData->row ?? [] as $row) {
            $number = (int) $row['r'] ?: count($rows) + 1;

            if ($number > $maxRows) {
                throw new RuntimeException('too_many_rows');
            }

            $cells = [];
            foreach ($row->c as $cell) {
                $cells[$this->columnIndex((string) $cell['r'], count($cells))] = $this->value($cell, $strings);
            }

            if ($cells !== []) {
                $width = max(array_keys($cells)) + 1;
                $rows[$number - 1] = array_map(fn (int $i): ?string => $cells[$i] ?? null, range(0, $width - 1));
            }
        }

        if ($rows === []) {
            return [];
        }

        return array_map(fn (int $i): array => $rows[$i] ?? [], range(0, max(array_keys($rows))));
    }

    /**
     * @param  list<string>  $strings
     */
    private function value(SimpleXMLElement $cell, array $strings): ?string
    {
        $value = match ((string) $cell['t']) {
            's' => $strings[(int) $cell->v] ?? null,
            'inlineStr' => $this->text($cell->is),
            'b' => ((string) $cell->v) === '1' ? 'true' : 'false',
            default => isset($cell->v) ? (string) $cell->v : null,
        };

        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    private function text(?SimpleXMLElement $node): string
    {
        if ($node === null) {
            return '';
        }

        if (isset($node->t)) {
            return (string) $node->t;
        }

        $text = '';
        foreach ($node->r ?? [] as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    private function columnIndex(string $reference, int $fallback): int
    {
        if (! preg_match('/^([A-Z]+)/', $reference, $match)) {
            return $fallback;
        }

        $index = 0;
        foreach (str_split($match[1]) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function xml(ZipArchive $zip, string $name): ?SimpleXMLElement
    {
        $content = $zip->getFromName($name);

        if ($content === false) {
            return null;
        }

        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

        return $xml === false ? null : $xml;
    }
}
