<?php

namespace Tests\Feature\Groups;

use App\Models\Notification;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Subscription;
use App\Models\User;
use App\Services\GroupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Plan hogar: premium para quien paga y 3 personas de su Hogar. */
class HouseholdPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('plans')->insert([
            ['id' => 1, 'name' => 'free', 'price_per_month' => 0, 'price_per_year' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'name' => 'premium', 'price_per_month' => 4999, 'price_per_year' => 59988, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function payer(string $basePlan = 'hogar'): User
    {
        $user = User::factory()->create();
        Profile::factory()->forOwner($user)->create(['is_main' => true]);
        $payment = Payment::create(['user_id' => $user->id, 'amount' => 9998, 'type' => 'transaction', 'method' => 'google_play', 'metadata' => ['base_plan_id' => $basePlan]]);
        Subscription::create(['user_id' => $user->id, 'plan_id' => 2, 'payment_id' => $payment->id, 'subscription_end_timestamp' => now()->addMonth()]);

        return $user;
    }

    /** Una cuenta vinculada al Hogar de quien paga. */
    private function member(User $payer, string $name): array
    {
        $user = User::factory()->create(['name' => $name]);
        Subscription::create(['user_id' => $user->id, 'plan_id' => 1]);
        $profile = Profile::factory()->forOwner($user)->create(['is_main' => true, 'name' => $name]);
        DB::table('profile_user')->insert(['profile_id' => $profile->id, 'user_id' => $payer->id, 'can_edit' => false]);
        app(GroupService::class)->addToHome($payer, $profile->id);

        return [$user, $profile];
    }

    public function test_quien_paga_el_plan_hogar_da_premium_a_tres_del_hogar(): void
    {
        $payer = $this->payer();
        [$lu] = $this->member($payer, 'Lu');
        [$tomi] = $this->member($payer, 'Tomi');
        $this->assertFalse($lu->fresh()->isPremium());

        $summary = $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => [$lu->id, $tomi->id]])->assertOk()->json();

        $this->assertTrue($summary['is_payer']);
        $this->assertEqualsCanonicalizing([$lu->id, $tomi->id], $summary['seat_user_ids']);
        $this->assertTrue($lu->fresh()->isPremium());
        $this->assertSame($payer->name, $this->actingAs($lu)->getJson('/api/household')->json('covered_by.name'));
        $this->assertTrue(Notification::where('kind', 'household_seat')->whereHas('users', fn ($q) => $q->where('users.id', $lu->id))->exists());
    }

    public function test_hasta_tres_y_solo_cuentas_del_hogar(): void
    {
        $payer = $this->payer();
        $ids = collect(range(1, 4))->map(fn ($i) => $this->member($payer, "P{$i}")[0]->id)->all();
        $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => $ids])->assertStatus(422);

        $outsider = User::factory()->create();
        $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => [$outsider->id]])->assertStatus(422);
    }

    public function test_sin_plan_hogar_no_hay_lugares(): void
    {
        $payer = $this->payer('mensual');
        [$lu] = $this->member($payer, 'Lu');

        $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => [$lu->id]])->assertStatus(422);
        $this->assertFalse($this->actingAs($payer)->getJson('/api/household')->json('is_payer'));
    }

    public function test_si_sale_del_hogar_pierde_el_premium(): void
    {
        $payer = $this->payer();
        [$lu, $luProfile] = $this->member($payer, 'Lu');
        [$tomi, $tomiProfile] = $this->member($payer, 'Tomi');
        $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => [$lu->id, $tomi->id]])->assertOk();
        $home = collect($this->actingAs($payer)->getJson('/api/groups')->json())->firstWhere('kind', 'home');

        $this->actingAs($payer)->putJson("/api/groups/{$home['id']}", ['profile_ids' => [$tomiProfile->id]])->assertOk();

        $this->assertFalse($lu->fresh()->isPremium());
        $this->assertTrue($tomi->fresh()->isPremium());
        $this->assertTrue(Notification::where('kind', 'household_seat_lost')->whereHas('users', fn ($q) => $q->where('users.id', $lu->id))->exists());
    }

    public function test_si_deja_de_pagar_los_lugares_no_dan_premium(): void
    {
        $payer = $this->payer();
        [$lu] = $this->member($payer, 'Lu');
        $this->actingAs($payer)->putJson('/api/household/seats', ['user_ids' => [$lu->id]])->assertOk();

        $payer->subscription->update(['subscription_end_timestamp' => now()->subDay()]);

        $this->assertFalse($lu->fresh()->isPremium());
    }
}
