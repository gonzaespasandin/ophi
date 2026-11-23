<?php

namespace App\Services\Anmat;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/**
 * Lee la grilla pública del sistema de retiros de ANMAT y devuelve solo los
 * retiros de alimentos. Cada celda puede traer varios valores (un retiro con
 * dos productos trae dos marcas, dos RNPA, etc.).
 */
class RecallsPageParser
{
    /**
     * @return array<int, array{anmat_id: int, niur: string, brands: array, denominations: array, rnpas: array, lots: string, company: string, reason: string, status: string, url: ?string}>
     */
    public function parse(string $html): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $grid = $xpath->query('//table[@id="ctl00_ContentPlaceHolder1_gv"]')->item(0);
        if (! $grid instanceof DOMElement) {
            throw new RuntimeException('No se encontró la grilla de retiros de ANMAT');
        }

        $recalls = [];
        foreach ($xpath->query('./tr|./tbody/tr', $grid) as $row) {
            $cells = [];
            foreach ($xpath->query('./td', $row) as $cell) {
                $cells[] = $this->values($xpath, $cell);
            }
            // ID, (vacío), NIUR, Familia, Marca, Denominación, RNPA, Lotes, Razón social, RNE, Motivo, Estado, Enlace.
            if (count($cells) < 12 || ($cells[3][0] ?? '') !== 'Alimentos' || ! ctype_digit($cells[0][0] ?? '')) {
                continue;
            }

            $url = collect($cells[12] ?? [])->first(fn ($value) => str_starts_with($value, 'http'));
            $recalls[] = [
                'anmat_id' => (int) $cells[0][0],
                'niur' => $cells[2][0] ?? '',
                'brands' => $this->filled($cells[4]),
                'denominations' => $this->filled($cells[5]),
                'rnpas' => $this->filled($cells[6]),
                'lots' => implode('; ', $this->filled($cells[7])),
                'company' => $cells[8][0] ?? '',
                'reason' => $cells[10][0] ?? '',
                'status' => $cells[11][0] ?? '',
                'url' => $url,
            ];
        }

        return $recalls;
    }

    /** @return array<int, string> */
    private function values(DOMXPath $xpath, DOMElement $cell): array
    {
        // Una celda con varios valores trae una tabla adentro (una fila por valor);
        // si no, puede traer un enlace o un span. Se usa el nivel más específico
        // para no contar dos veces el mismo texto.
        foreach (['.//td[not(.//td)]', './/span', './/a'] as $query) {
            $values = [];
            foreach ($xpath->query($query, $cell) as $node) {
                $text = $this->text($node->textContent);
                if ($text !== '') {
                    $values[] = $text;
                }
            }
            if ($values !== []) {
                return array_values(array_unique($values));
            }
        }

        return [$this->text($cell->textContent)];
    }

    private function text(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /** @return array<int, string> */
    private function filled(array $values): array
    {
        return array_values(array_filter($values, fn ($value) => $value !== ''));
    }
}
