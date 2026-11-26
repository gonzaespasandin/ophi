<?php

namespace App\Services\GooglePlay;

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Activa premium a partir de una compra de Google Play, después de
 * verificarla con Google. Nunca confía en lo que manda la app: el producto,
 * el estado, el vencimiento y la cuenta salen de la respuesta de Google.
 */
class GooglePlayPurchaseService
{
    private const PREMIUM_PLAN_ID = 2;

    public function __construct(private readonly GooglePlayClient $client) {}

    /** El id que la app manda a Google con la compra (hash del id de la cuenta). */
    public static function accountIdFor(User $user): string
    {
        return hash('sha256', 'ophi-user-'.$user->id);
    }

    /**
     * @throws GooglePlayException si Google no confirma la compra
     * @throws PurchaseRejectedException si la compra no sirve para esta cuenta
     */
    public function confirm(User $user, string $productId, string $purchaseToken): Subscription
    {
        if ($productId !== config('services.google_play.premium_product_id')) {
            throw new PurchaseRejectedException('Ese producto no es el plan premium', 422);
        }

        $subscription = $this->client->subscription($purchaseToken);

        if ($subscription->productId !== $productId || ! $subscription->grantsAccess() || ! $subscription->expiresAt) {
            throw new PurchaseRejectedException('La suscripción no está activa en Google Play', 422);
        }

        if ($subscription->obfuscatedAccountId !== self::accountIdFor($user)) {
            throw new PurchaseRejectedException('La compra pertenece a otra cuenta', 422);
        }

        $usedByOther = Payment::where('method', 'google_play')
            ->where('metadata->purchase_token', $purchaseToken)
            ->where('user_id', '!=', $user->id)
            ->exists();

        if ($usedByOther) {
            throw new PurchaseRejectedException('La compra ya se usó en otra cuenta', 409);
        }

        $userPlan = DB::transaction(function () use ($user, $productId, $purchaseToken, $subscription) {
            $plan = Plan::findOrFail(self::PREMIUM_PLAN_ID);
            $payment = Payment::where('user_id', $user->id)
                ->where('method', 'google_play')
                ->where('metadata->purchase_token', $purchaseToken)
                ->first();

            $metadata = [
                'source' => 'google_play',
                'product_id' => $productId,
                'purchase_token' => $purchaseToken,
                'expires_at' => $subscription->expiresAt->toIso8601String(),
                'offer_id' => $subscription->offerId,
                'base_plan_id' => $subscription->basePlanId,
            ];
            $trial = $subscription->isTrial(config('services.google_play.trial_offer_id'));
            $annual = \App\Support\PlayPlans::isAnnual($subscription->basePlanId);
            // El plan hogar cuesta como dos cuentas.
            $seats = \App\Support\PlayPlans::isHousehold($subscription->basePlanId) ? 2 : 1;

            // La misma compra confirmada dos veces (reintento de la app) no suma pagos.
            if ($payment) {
                $payment->update(['metadata' => $metadata]);
            } else {
                $payment = Payment::create([
                    'user_id' => $user->id,
                    // La prueba gratis no cobra: el primer cobro llega como renovación.
                    'amount' => $trial ? 0 : $seats * ($annual ? $plan->price_per_year : $plan->price_per_month),
                    'type' => $trial ? 'trial' : 'transaction',
                    'method' => 'google_play',
                    'metadata' => $metadata,
                ]);
            }

            $userPlan = Subscription::firstOrNew(['user_id' => $user->id]);
            $userPlan->fill([
                'plan_id' => $plan->id,
                'payment_id' => $payment->id,
                'subscription_start_timestamp' => $userPlan->plan_id === $plan->id ? $userPlan->subscription_start_timestamp : now(),
                'subscription_end_timestamp' => $subscription->expiresAt,
                'auto_renovate' => true,
            ])->save();

            $premiumRoleId = DB::table('roles')->where('name', 'premium')->value('id');
            if ($premiumRoleId) {
                DB::table('role_user')->updateOrInsert(['user_id' => $user->id, 'role_id' => $premiumRoleId]);
            }

            return $userPlan;
        });

        if (! $subscription->acknowledged) {
            $this->client->acknowledge($productId, $purchaseToken);
        }

        return $userPlan->load('plan');
    }
}
