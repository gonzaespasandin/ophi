<?php

namespace Tests\Feature\Anmat;

use App\Models\AnmatGlutenFreeProduct;
use App\Models\AnmatRecall;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Anmat\AnmatImporter;
use App\Services\Anmat\GlutenFreeListingParser;
use App\Services\Anmat\RecallsPageParser;
use App\Support\Rnpa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/** Listado de alimentos libres de gluten y retiros de ANMAT, cruzados por RNPA. */
class AnmatTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_clave_del_rnpa_ignora_el_formato_y_los_ceros_de_adelante(): void
    {
        $this->assertSame('2700025336', Rnpa::key('027-00-025336'));
        $this->assertSame('2700025336', Rnpa::key('RNPA N° 2700025336'));
        $this->assertSame('2590773', Rnpa::key('02-590773'));
        $this->assertNull(Rnpa::key('12-34'));
        $this->assertNull(Rnpa::key(null));
    }

    public function test_lee_el_excel_del_listado_alg(): void
    {
        $rows = iterator_to_array(app(GlutenFreeListingParser::class)->parse($this->listingXlsx()), false);

        $this->assertCount(2, $rows);
        $this->assertSame(['anmat_id' => 47534, 'rnpa' => '027-00-025336', 'brand' => 'PLENY', 'fantasy_name' => 'FRUTILLA LIGHT', 'denomination' => 'BARRA DE CEREAL SABOR FRUTILLA, LIBRE DE GLUTEN', 'product_type' => 'BARRAS DE CEREAL', 'status' => 'VIGENTE'], $rows[0]);
        $this->assertSame('BAJA PROVISORIA', $rows[1]['status']);
    }

    public function test_el_producto_con_rnpa_del_listado_trae_el_sello_y_el_que_no_esta_vigente_no(): void
    {
        app(AnmatImporter::class)->importGlutenFree($this->listingXlsx());
        $user = User::factory()->create();
        $certified = $this->product('Barra frutilla', '2700025336', '7790000000017');
        $suspended = $this->product('Galletitas', '200111222', '7790000000024');

        $this->actingAs($user)->postJson('/api/scanner/process', ['codigo' => $certified->barcode])
            ->assertOk()
            ->assertJsonPath('anmat_gluten_free.brand', 'PLENY')
            ->assertJsonPath('anmat_gluten_free.current', true);
        $this->actingAs($user)->postJson('/api/scanner/process', ['codigo' => $suspended->barcode])
            ->assertOk()
            ->assertJsonPath('anmat_gluten_free', null);
    }

    public function test_reimportar_borra_lo_que_ya_no_figura(): void
    {
        $importer = app(AnmatImporter::class);
        $importer->importGlutenFree($this->listingXlsx());
        $this->travel(1)->minutes();
        $importer->importGlutenFree($this->listingXlsx(onlyFirst: true));

        $this->assertSame([47534], AnmatGlutenFreeProduct::pluck('anmat_id')->all());
    }

    public function test_la_busqueda_por_rnpa_o_por_nombre(): void
    {
        app(AnmatImporter::class)->importGlutenFree($this->listingXlsx());
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/anmat/gluten-free?rnpa=027-00-025336')->assertOk()->assertJsonPath('results.0.brand', 'PLENY');
        $this->actingAs($user)->getJson('/api/anmat/gluten-free?q=pleny frutilla')->assertOk()->assertJsonCount(1, 'results');
        $this->actingAs($user)->getJson('/api/anmat/gluten-free?q=ab')->assertUnprocessable();
    }

    public function test_lee_solo_los_retiros_de_alimentos_con_varios_productos(): void
    {
        $recalls = app(RecallsPageParser::class)->parse(file_get_contents(base_path('tests/Fixtures/anmat_retiros.html')));

        $this->assertSame([3038, 3045], array_column($recalls, 'anmat_id'));
        $this->assertSame(['027-00-007178', '027-00-007179'], $recalls[0]['rnpas']);
        $this->assertSame(['CHANTYPAK - PURATOS', 'AMBIANTE - PURATOS'], $recalls[0]['brands']);
        $this->assertSame('ALIMENTO CONTAMINADO CON UN QUIMICO', $recalls[1]['reason']);
    }

    public function test_un_retiro_en_curso_avisa_a_quien_escaneo_el_producto_y_aparece_en_la_ficha(): void
    {
        $scanner = User::factory()->create();
        $other = User::factory()->create();
        $canela = $this->product('Canela molida', '7100021311', '7790000000031');
        DB::table('scans_history')->insert(['user_id' => $scanner->id, 'product_id' => $canela->id, 'scanned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $html = file_get_contents(base_path('tests/Fixtures/anmat_retiros.html'));
        $importer = app(AnmatImporter::class);

        // Finalizados: no avisan ni se muestran.
        $importer->importRecalls($html);
        $this->actingAs($scanner)->getJson('/api/notifications')->assertJsonCount(0);

        $result = $importer->importRecalls(str_replace('Finalizado', 'Activo / En curso', $html));
        $this->assertSame(2, $result['new_active']);
        $this->assertSame(1, $result['notified_users']);

        $this->actingAs($scanner)->getJson('/api/notifications')
            ->assertJsonCount(1)
            ->assertJsonPath('0.product.id', $canela->id)
            ->assertJsonPath('0.recall.active', true);
        $this->actingAs($other)->getJson('/api/notifications')->assertJsonCount(0);
        $this->actingAs($other)->postJson('/api/scanner/process', ['codigo' => $canela->barcode])
            ->assertJsonPath('anmat_recalls.0.reason', 'ALIMENTO CONTAMINADO CON UN QUIMICO');

        // Volver a importar no repite el aviso; descartarlo lo saca de la lista.
        $importer->importRecalls(str_replace('Finalizado', 'Activo / En curso', $html));
        $id = $this->actingAs($scanner)->getJson('/api/notifications')->json('0.id');
        $this->actingAs($scanner)->postJson("/api/notifications/{$id}/dismiss")->assertOk();
        $this->actingAs($scanner)->getJson('/api/notifications')->assertJsonCount(0);
        $this->assertSame(2, AnmatRecall::count());
    }

    private function product(string $name, string $rnpa, string $barcode): Product
    {
        $brand = Brand::firstOrCreate(['name' => 'Marca']);
        $category = Category::firstOrCreate(['name' => 'Almacén']);

        return Product::create(['name' => $name, 'rnpa' => $rnpa, 'barcode' => $barcode, 'brand_id' => $brand->id, 'category_id' => $category->id, 'origin' => 'Argentina']);
    }

    /** Un Excel mínimo con la misma forma que el que exporta ANMAT. */
    private function listingXlsx(bool $onlyFirst = false): string
    {
        $rows = [
            ['id', 'rnpa', 'marca', 'nombreFantasia', 'denominacionventa', 'TipoProducto', 'Estado', 'activo'],
            ['47534', '027-00-025336', 'PLENY', 'FRUTILLA LIGHT', "BARRA DE CEREAL SABOR FRUTILLA,\nLIBRE DE GLUTEN", 'BARRAS DE CEREAL', 'VIGENTE', 'Sí'],
            ['47538', '002-00-111222', 'SOLAZTECA', 'NO REGISTRA', 'GALLETITAS - LIBRE DE GLUTEN', 'GALLETITAS', 'BAJA PROVISORIA', 'Sí'],
        ];
        if ($onlyFirst) {
            array_pop($rows);
        }
        $strings = [];
        $sheet = '';
        foreach ($rows as $r => $row) {
            $sheet .= '<x:row r="'.($r + 1).'">';
            foreach ($row as $c => $value) {
                $strings[] = $value;
                $sheet .= '<x:c r="'.chr(65 + $c).($r + 1).'" t="s"><x:v>'.(count($strings) - 1).'</x:v></x:c>';
            }
            $sheet .= '</x:row>';
        }
        $ns = 'xmlns:x="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $sst = '<?xml version="1.0" encoding="utf-8"?><x:sst '.$ns.'>'.implode('', array_map(fn ($s) => '<x:si><x:t>'.htmlspecialchars($s).'</x:t></x:si>', $strings)).'</x:sst>';
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', $sst);
        $zip->addFromString('xl/worksheets/sheet.xml', '<?xml version="1.0" encoding="utf-8"?><x:worksheet '.$ns.'><x:sheetData>'.$sheet.'</x:sheetData></x:worksheet>');
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
