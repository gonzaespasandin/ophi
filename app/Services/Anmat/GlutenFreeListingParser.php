<?php

namespace App\Services\Anmat;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Lee el Excel del Listado Integrado ALG sin librerías: es un zip con las
 * cadenas en sharedStrings.xml y las filas en la primera hoja.
 */
class GlutenFreeListingParser
{
    private const COLUMNS = ['id', 'rnpa', 'marca', 'nombrefantasia', 'denominacionventa', 'tipoproducto', 'estado'];

    /**
     * @return \Generator<int, array{anmat_id: int, rnpa: string, brand: string, fantasy_name: string, denomination: string, product_type: string, status: string}>
     */
    public function parse(string $xlsx): \Generator
    {
        $path = tempnam(sys_get_temp_dir(), 'alg');
        file_put_contents($path, $xlsx);

        try {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                throw new RuntimeException('El listado ALG no es un Excel válido');
            }
            $strings = $this->sharedStrings((string) $zip->getFromName('xl/sharedStrings.xml'));
            $sheetName = $this->firstSheet($zip);
            $sheet = $zip->getFromName($sheetName);
            $zip->close();
            if ($sheet === false) {
                throw new RuntimeException('El listado ALG no tiene hojas');
            }

            $header = null;
            foreach ($this->rows($sheet, $strings) as $row) {
                if ($header === null) {
                    $header = array_map(fn ($name) => mb_strtolower(trim($name)), $row);
                    if (array_diff(self::COLUMNS, $header) !== []) {
                        throw new RuntimeException('Cambiaron las columnas del listado ALG: '.implode(', ', $header));
                    }
                    continue;
                }

                $value = fn (string $column) => trim((string) ($row[array_search($column, $header, true)] ?? ''));
                if ($value('id') === '' || $value('rnpa') === '') {
                    continue;
                }

                yield [
                    'anmat_id' => (int) $value('id'),
                    'rnpa' => $value('rnpa'),
                    'brand' => $value('marca'),
                    'fantasy_name' => $value('nombrefantasia'),
                    'denomination' => preg_replace('/\s+/u', ' ', $value('denominacionventa')),
                    'product_type' => $value('tipoproducto'),
                    'status' => $value('estado'),
                ];
            }
        } finally {
            @unlink($path);
        }
    }

    private function firstSheet(ZipArchive $zip): string
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name)) {
                return $name;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return array<int, string> */
    private function sharedStrings(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $reader = new XMLReader();
        $reader->XML($xml);
        $strings = [];
        $current = null;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $current = '';
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && $current !== null) {
                $current .= $reader->readString();
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                $strings[] = $current;
                $current = null;
            }
        }
        $reader->close();

        return $strings;
    }

    /** @return \Generator<int, array<int, string>> */
    private function rows(string $xml, array $strings): \Generator
    {
        $reader = new XMLReader();
        $reader->XML($xml);
        $row = null;
        $column = 0;
        $type = '';
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                $row = [];
            } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c' && $row !== null) {
                $column = $this->columnIndex((string) $reader->getAttribute('r'), count($row));
                $type = (string) $reader->getAttribute('t');
                $row[$column] = '';
            } elseif ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, ['v', 't'], true) && $row !== null) {
                $text = $reader->readString();
                $row[$column] = $type === 's' ? ($strings[(int) $text] ?? '') : ($row[$column] ?? '').$text;
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $row !== null) {
                ksort($row);
                yield array_values(array_replace(array_fill(0, (int) max(array_keys($row) ?: [0]) + 1, ''), $row));
                $row = null;
            }
        }
        $reader->close();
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
}
