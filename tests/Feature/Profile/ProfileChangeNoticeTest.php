<?php

namespace Tests\Feature\Profile;

use App\Models\Ingredient;
use App\Models\Notification;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Quien tiene agregado un perfil se entera cuando cambian sus restricciones. */
class ProfileChangeNoticeTest extends TestCase
{
    use RefreshDatabase;

    private function ingredient(string $name, ?Ingredient $parent = null): Ingredient
    {
        $ingredient = Ingredient::create(['name' => $name]);
        if ($parent) {
            DB::table('ingredient_ingredient')->insert(['parent_id' => $parent->id, 'child_id' => $ingredient->id]);
        }

        return $ingredient;
    }

    /** Lucía (con su cuenta) está vinculada a la familia de Gonzalo. */
    private function linked(): array
    {
        $lucia = User::factory()->create();
        $gonzalo = User::factory()->create();
        $profile = Profile::factory()->forOwner($lucia)->create(['name' => 'Lucía', 'is_main' => true]);
        DB::table('profile_user')->insert(['profile_id' => $profile->id, 'user_id' => $gonzalo->id, 'can_edit' => false]);

        return [$lucia, $gonzalo, $profile];
    }

    private function noticesFor(User $user)
    {
        return Notification::whereHas('users', fn ($q) => $q->where('users.id', $user->id))->where('kind', 'profile_changed')->get();
    }

    public function test_avisa_a_quien_lo_tiene_agregado_con_la_familia(): void
    {
        [$lucia, $gonzalo, $profile] = $this->linked();
        $alergias = $this->ingredient('Alergias');
        $frutos = $this->ingredient('Nueces y semillas', $alergias);
        $mani = $this->ingredient('Maní', $frutos);

        $this->actingAs($lucia)->putJson("/api/profiles/{$profile->id}", ['ingredients' => [$mani->id]])->assertOk();

        $notices = $this->noticesFor($gonzalo);
        $this->assertCount(1, $notices);
        $this->assertSame('Lucía agregó Maní a sus alergias', $notices[0]->title);
        $this->assertSame($profile->id, $notices[0]->data['profile_id']);
        // Quien lo editó no se avisa a sí misma.
        $this->assertCount(0, $this->noticesFor($lucia));
    }

    public function test_un_guardado_con_varias_familias_es_un_solo_aviso(): void
    {
        [$lucia, $gonzalo, $profile] = $this->linked();
        $intolerancias = $this->ingredient('Intolerancias');
        $gluten = $this->ingredient('Gluten', $intolerancias);
        $lactosa = $this->ingredient('Lactosa', $intolerancias);
        $dietas = $this->ingredient('Dietas especiales');
        $vegano = $this->ingredient('Vegano', $dietas);
        $profile->ingredients()->attach($vegano->id);

        $this->actingAs($lucia)->putJson("/api/profiles/{$profile->id}", ['ingredients' => [$gluten->id, $lactosa->id]])->assertOk();

        $notices = $this->noticesFor($gonzalo);
        $this->assertCount(1, $notices);
        $this->assertSame('Lucía cambió su perfil', $notices[0]->title);
        $this->assertStringContainsString('Gluten y Lactosa a sus intolerancias', $notices[0]->body);
        $this->assertStringContainsString('Vegano de sus dietas', $notices[0]->body);
    }

    public function test_sacar_algo_avisa_que_hay_mas_aptos(): void
    {
        [$lucia, $gonzalo, $profile] = $this->linked();
        $gluten = $this->ingredient('Gluten', $this->ingredient('Intolerancias'));
        $profile->ingredients()->attach($gluten->id);

        $this->actingAs($lucia)->putJson("/api/profiles/{$profile->id}", ['ingredients' => []])->assertOk();

        $this->assertSame('Lucía sacó Gluten de sus intolerancias', $this->noticesFor($gonzalo)[0]->title);
    }

    public function test_lo_que_evita_por_nombre_tambien_cuenta(): void
    {
        [$lucia, $gonzalo, $profile] = $this->linked();

        $this->actingAs($lucia)->putJson("/api/profiles/{$profile->id}", ['custom_terms' => ['colorante']])->assertOk();

        $this->assertSame('Lucía agregó «colorante» a lo que evita', $this->noticesFor($gonzalo)[0]->title);
    }

    public function test_sin_cambios_de_restricciones_no_avisa(): void
    {
        [$lucia, $gonzalo, $profile] = $this->linked();

        $this->actingAs($lucia)->putJson("/api/profiles/{$profile->id}", ['name' => 'Lu', 'ingredients' => []])->assertOk();

        $this->assertCount(0, $this->noticesFor($gonzalo));
    }

    public function test_si_lo_edita_quien_lo_comparte_se_avisa_a_la_duena(): void
    {
        $mom = User::factory()->create();
        $dad = User::factory()->create();
        $child = Profile::factory()->forOwner($mom)->create(['name' => 'Juana', 'is_main' => false]);
        DB::table('profile_user')->insert(['profile_id' => $child->id, 'user_id' => $dad->id, 'can_edit' => true]);
        $gluten = $this->ingredient('Gluten', $this->ingredient('Intolerancias'));

        $this->actingAs($dad)->putJson("/api/profiles/{$child->id}", ['ingredients' => [$gluten->id]])->assertOk();

        $this->assertSame('Juana agregó Gluten a sus intolerancias', $this->noticesFor($mom)[0]->title);
        $this->assertCount(0, $this->noticesFor($dad));
    }
}
