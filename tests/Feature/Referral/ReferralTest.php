<?php

namespace Tests\Feature\Referral;

use App\Models\PremiumGrant;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Invitaciones: quien usa un código y quien invitó reciben premium de regalo. */
class ReferralTest extends TestCase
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

    private function user(int $planId = 1, ?\DateTimeInterface $createdAt = null): User
    {
        $user = User::factory()->create($createdAt ? ['created_at' => $createdAt] : []);
        Subscription::create(['user_id' => $user->id, 'plan_id' => $planId]);

        return $user->fresh();
    }

    private function codeOf(User $user): string
    {
        return $this->actingAs($user)->getJson('/api/referrals')->assertOk()->json('code');
    }

    public function test_los_dos_reciben_un_mes_de_premium(): void
    {
        $ana = $this->user();
        $leo = $this->user();
        $code = $this->codeOf($ana);

        $this->actingAs($leo)->postJson('/api/referrals/redeem', ['code' => strtolower($code)])->assertOk();

        $this->assertTrue($leo->fresh()->isPremium());
        $this->assertTrue($ana->fresh()->isPremium());
        $this->actingAs($leo)->getJson('/api/subscription')->assertJsonPath('grant.reason', 'referred');
        $this->actingAs($ana)->getJson('/api/referrals')->assertJsonPath('invited_count', 1);
        $this->actingAs($leo)->getJson('/api/referrals')->assertJsonPath('can_redeem', false);
    }

    public function test_no_se_puede_usar_dos_veces_ni_el_propio_ni_con_una_cuenta_vieja(): void
    {
        $ana = $this->user();
        $leo = $this->user();
        $vieja = $this->user(createdAt: now()->subDays(40));
        $code = $this->codeOf($ana);

        $this->actingAs($ana)->postJson('/api/referrals/redeem', ['code' => $code])->assertUnprocessable()->assertJsonPath('errors.code.0', 'Ese es tu propio código: compartilo con alguien más');
        $this->actingAs($leo)->postJson('/api/referrals/redeem', ['code' => 'NOEXISTE'])->assertUnprocessable();
        $this->actingAs($leo)->postJson('/api/referrals/redeem', ['code' => $code])->assertOk();
        $this->actingAs($leo)->postJson('/api/referrals/redeem', ['code' => $code])->assertUnprocessable();
        $this->actingAs($vieja)->postJson('/api/referrals/redeem', ['code' => $code])->assertUnprocessable();
        $this->assertFalse($vieja->fresh()->isPremium());
    }

    public function test_quien_invita_cobra_hasta_seis_regalos_por_anio(): void
    {
        $ana = $this->user();
        $code = $this->codeOf($ana);
        for ($i = 0; $i < ReferralService::MAX_REWARDS_PER_YEAR + 2; $i++) {
            $this->actingAs($this->user())->postJson('/api/referrals/redeem', ['code' => $code])->assertOk();
        }

        $this->assertSame(ReferralService::MAX_REWARDS_PER_YEAR, PremiumGrant::where('user_id', $ana->id)->count());
        $this->actingAs($ana)->getJson('/api/referrals')->assertJsonPath('rewards_left_this_year', 0)->assertJsonPath('invited_count', 8);
    }

    public function test_con_premium_pago_el_regalo_espera_y_arranca_al_dejar_de_pagar(): void
    {
        $ana = $this->user(planId: 2);
        $code = $this->codeOf($ana);
        $this->actingAs($this->user())->postJson('/api/referrals/redeem', ['code' => $code])->assertOk();

        $this->actingAs($ana)->getJson('/api/subscription')->assertJsonPath('grant', null)->assertJsonPath('pending_grant_days', 30);
        $this->assertNull(PremiumGrant::where('user_id', $ana->id)->value('starts_at'));

        Subscription::where('user_id', $ana->id)->update(['plan_id' => 1]);
        $this->assertTrue($ana->fresh()->isPremium());
        $grant = PremiumGrant::where('user_id', $ana->id)->sole();
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $grant->ends_at->timestamp, 5);

        $this->travel(31)->days();
        $this->assertFalse($ana->fresh()->isPremium());
    }
}
