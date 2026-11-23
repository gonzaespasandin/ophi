<?php

namespace App\Services\Anmat;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Descarga los datos públicos de ANMAT. Sus servidores no mandan la cadena de
 * certificados completa (la raíz Sectigo R46 no está en todos los sistemas),
 * así que se verifica contra esa raíz, guardada en resources/certs.
 */
class AnmatClient
{
    public const GLUTEN_FREE_URL = 'https://listadoalg.anmat.gob.ar/Home';

    public const RECALLS_URL = 'https://retirosmercado.anmat.gob.ar/consultaExterna.aspx';

    /** El Excel del Listado Integrado ALG (botón "Exportar" del sitio, sin filtros). */
    public function glutenFreeListing(): string
    {
        $client = $this->client();
        $page = $client->get(self::GLUTEN_FREE_URL)->throw()->body();

        $fields = $this->hiddenFields($page);
        foreach (['ddTipoProducto', 'ddEstado'] as $select) {
            $fields['ctl00$ContentPlaceHolder1$'.$select] = '-1';
        }
        foreach (['txtDenominacion', 'txtRNPA', 'txtMarcaFantasia'] as $text) {
            $fields['ctl00$ContentPlaceHolder1$'.$text] = '';
        }
        $fields['ctl00$ContentPlaceHolder1$cmdExportar'] = 'Exportar';

        $response = $client->asForm()->post(self::GLUTEN_FREE_URL, $fields)->throw();
        if (! str_contains((string) $response->header('Content-Type'), 'spreadsheet')) {
            throw new RuntimeException('ANMAT no devolvió el Excel del listado ALG');
        }

        return $response->body();
    }

    /** La página del sistema de retiros con todos los retiros publicados. */
    public function recallsPage(): string
    {
        return $this->client()->get(self::RECALLS_URL)->throw()->body();
    }

    private function client(): PendingRequest
    {
        return Http::withOptions([
            'verify' => resource_path('certs/sectigo-public-server-root-r46.pem'),
            'cookies' => new \GuzzleHttp\Cookie\CookieJar(),
        ])
            ->withUserAgent('ophi/1.0 (+https://ophi.app)')
            ->timeout(300)
            ->retry(2, 2000);
    }

    /** @return array<string, string> */
    private function hiddenFields(string $html): array
    {
        preg_match_all('/<input type="hidden" name="([^"]+)" id="[^"]*" value="([^"]*)"/', $html, $matches, PREG_SET_ORDER);

        $fields = [];
        foreach ($matches as [, $name, $value]) {
            $fields[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
        }

        return $fields;
    }
}
