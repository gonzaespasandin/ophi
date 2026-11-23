<?php

namespace Tests\Feature\Profile;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Las apps suben una foto por perfil; solo la cuenta dueña la puede ver. */
class ProfileAvatarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_el_dueno_sube_una_foto_y_queda_cuadrada_de_512(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();

        $response = $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", [
            'image' => UploadedFile::fake()->image('foto.jpg', 1200, 900),
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('profile.id', $profile->id);
        $path = $profile->fresh()->avatar;
        Storage::disk('local')->assertExists($path);
        [$width, $height] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame([512, 512], [$width, $height]);
        $this->assertStringContainsString("/api/profiles/{$profile->id}/avatar?v=", $response->json('profile.avatar_url'));
    }

    public function test_la_foto_nueva_reemplaza_a_la_anterior(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();

        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('a.png', 300, 300)], ['Accept' => 'application/json'])->assertOk();
        $first = $profile->fresh()->avatar;
        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('b.png', 300, 300)], ['Accept' => 'application/json'])->assertOk();

        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($profile->fresh()->avatar);
    }

    public function test_el_dueno_ve_la_foto_y_otra_cuenta_no(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();
        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json']);

        $this->actingAs($owner)->get("/api/profiles/{$profile->id}/avatar")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($intruder)->getJson("/api/profiles/{$profile->id}/avatar")->assertNotFound();
    }

    public function test_otra_cuenta_no_puede_cambiar_la_foto(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();

        $this->actingAs($intruder)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json'])
            ->assertNotFound();
        $this->assertNull($profile->fresh()->avatar);
    }

    public function test_un_archivo_que_no_es_foto_se_rechaza(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();

        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", [
            'image' => UploadedFile::fake()->create('virus.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_quitar_la_foto_borra_el_archivo(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();
        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json']);
        $path = $profile->fresh()->avatar;

        $this->actingAs($owner)->deleteJson("/api/profiles/{$profile->id}/avatar")
            ->assertOk()
            ->assertJsonPath('profile.avatar_url', null);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_la_lista_de_perfiles_trae_la_url_de_la_foto(): void
    {
        $owner = User::factory()->create();
        $profile = Profile::factory()->forOwner($owner)->create();
        $this->actingAs($owner)->post("/api/profiles/{$profile->id}/avatar", ['image' => UploadedFile::fake()->image('a.jpg', 300, 300)], ['Accept' => 'application/json']);

        $listed = collect($this->actingAs($owner)->getJson('/api/user-profiles')->json())->firstWhere('id', $profile->id);
        $this->assertNotNull($listed['avatar_url']);
    }
}
