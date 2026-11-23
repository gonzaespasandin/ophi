<?php

namespace Tests\Feature\Profile;

use App\Models\Ingredient;
use App\Models\Profile;
use App\Models\User;
use App\Services\CompatibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Sensibilidad por restricción: estricta (tampoco trazas) o tolera trazas. */
class ProfileCareTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->name = $name;
        $ingredient->save();

        return $ingredient->fresh('parents');
    }

    public function test_se_guarda_y_se_devuelve_quien_tolera_trazas(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();
        $mani = $this->ingredient('maní');
        $lactosa = $this->ingredient('lactosa');

        $this->actingAs($owner)->putJson("/api/profiles/{$profile->id}", [
            'ingredients' => [$mani->id, $lactosa->id],
            'care' => [$lactosa->id => 1],
        ])->assertOk();

        $listed = collect($this->actingAs($owner)->getJson('/api/user-profiles')->json())->firstWhere('id', $profile->id);
        $this->assertEquals([(string) $lactosa->id => 1], $listed['ingredient_care']);

        // Cambiar solo la sensibilidad no toca la lista.
        $this->actingAs($owner)->putJson("/api/profiles/{$profile->id}", ['care' => [$lactosa->id => 0]])->assertOk();
        $this->assertSame([0, 0], $profile->ingredients()->orderBy('ingredients.id')->get()->pluck('pivot.care')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, $profile->ingredients()->count());
    }

    public function test_una_sensibilidad_invalida_se_rechaza(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();
        $mani = $this->ingredient('maní');

        $this->actingAs($owner)->putJson("/api/profiles/{$profile->id}", ['ingredients' => [$mani->id], 'care' => [$mani->id => 5]])
            ->assertUnprocessable();
    }

    public function test_la_traza_solo_cuenta_para_la_restriccion_estricta(): void
    {
        $owner = User::factory()->create();
        $mani = $this->ingredient('maní');
        $strict = Profile::factory()->forOwner($owner)->create(['name' => 'Ana']);
        $strict->ingredients()->attach($mani->id, ['care' => 0]);
        $tolerant = Profile::factory()->forOwner($owner)->create(['name' => 'Beto']);
        $tolerant->ingredients()->attach($mani->id, ['care' => 1]);

        $result = app(CompatibilityService::class)->forProfiles(
            Profile::with('ingredients')->whereIn('id', [$strict->id, $tolerant->id])->get(),
            collect([$mani]),
            fn () => true,
        );

        $this->assertSame('warning', $result[$strict->id]['status']);
        $this->assertSame('safe', $result[$tolerant->id]['status']);
    }
}
