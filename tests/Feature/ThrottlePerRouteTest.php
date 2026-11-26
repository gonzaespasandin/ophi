<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Los límites de una ruta no se gastan con las llamadas a otras rutas limitadas. */
class ThrottlePerRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_metricas_no_agotan_el_limite_de_estoy_en_el_super(): void
    {
        $user = User::factory()->create();
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->postJson('/api/metrics/events', ['name' => 'app_open']);
        }

        // Sin personas en el Hogar responde 422 (no 429): el límite propio de la ruta sigue entero.
        $this->actingAs($user)->postJson('/api/household/at-store')->assertStatus(422);
    }
}
