<?php

namespace Tests\Feature\Profile;

use App\Models\Ingredient;
use App\Models\Profile;
use App\Models\User;
use App\Services\CompatibilityService;
use App\Support\CustomTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ingredientes que el perfil evita y no están en la lista: se buscan por nombre en el envase. */
class CustomTermsTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient->fresh('parents');
    }

    public function test_coincide_sin_tildes_ni_mayusculas_y_dentro_del_nombre(): void
    {
        $this->assertSame('Sésamo', CustomTerms::match('Semillas de SESAMO tostado', ['Sésamo']));
        $this->assertSame('nuez', CustomTerms::match('nuez moscada', ['eritritol', 'nuez']));
        $this->assertNull(CustomTerms::match('harina de trigo', ['sésamo']));
    }

    public function test_limpia_repetidos_cortos_y_largos(): void
    {
        $clean = CustomTerms::clean(['  Sésamo ', 'sesamo', 'ab', str_repeat('x', 41), 'Eritritol']);

        $this->assertSame(['Sésamo', 'Eritritol'], $clean);
    }

    public function test_se_guardan_limpios_y_se_devuelven_con_el_perfil(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();

        $this->actingAs($owner)->putJson("/api/profiles/{$profile->id}", ['custom_terms' => ['sésamo', 'Sesamo', 'eritritol']])->assertOk();

        $listed = collect($this->actingAs($owner)->getJson('/api/user-profiles')->json())->firstWhere('id', $profile->id);
        $this->assertSame(['sésamo', 'eritritol'], $listed['custom_terms']);

        $this->actingAs($owner)->putJson("/api/profiles/{$profile->id}", ['custom_terms' => array_fill(0, 21, 'x')])->assertUnprocessable();
    }

    public function test_el_veredicto_marca_lo_escrito_a_mano_tambien_como_traza(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create(['custom_terms' => ['sésamo']]);
        $harina = $this->ingredient('harina de trigo');
        $sesamo = $this->ingredient('semillas de sesamo');

        $compatibility = app(CompatibilityService::class)->forProfiles(collect([$profile->load('ingredients')]), collect([$harina, $sesamo]), fn () => false);
        $this->assertSame('unsafe', $compatibility[$profile->id]['status']);
        $this->assertSame(['semillas de sesamo'], $compatibility[$profile->id]['matches']);

        $asTrace = app(CompatibilityService::class)->forProfiles(collect([$profile]), collect([$harina, $sesamo]), fn ($ingredient) => $ingredient->id === $sesamo->id);
        $this->assertSame('warning', $asTrace[$profile->id]['status']);
        $this->assertSame(['semillas de sesamo'], $asTrace[$profile->id]['trace_matches']);
    }
}
