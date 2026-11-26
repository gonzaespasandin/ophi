<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\GooglePlayException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Que premium venza. Una suscripción de Google Play se renueva sola: antes de
 * su vencimiento se le pregunta a Google y, si se cobró el período siguiente,
 * se extiende (y se registra el cobro); si no, pasa a gratis. Las demás
 * (la web, las que da un admin) pasan a gratis al vencer.
 */
class SubscriptionExpiryService
{
    /** Cuánto antes del vencimiento se le pregunta a Google por la renovación. */
    private const RENEWAL_LOOKAHEAD_HOURS = 2;

    /** Si Google no responde, se espera hasta tantos días después del vencimiento antes de pasar a gratis. */
    private const GOOGLE_DOWN_GRACE_DAYS = 3;

    public function __construct(private readonly GooglePlayClient $play) {}

    /**
     * La tarea periódica: renovaciones próximas o vencidas de Google Play y
     * vencimientos del resto.
     *
     * @return array{renewed: int, expired: int, unchanged: int}
     */
    public function runDue(): array
    {
        $counts = ['renewed' => 0, 'expired' => 0, 'unchanged' => 0];
        Subscription::with(['payment', 'user'])
            ->where('plan_id', 2)
            ->whereNotNull('subscription_end_timestamp')
            ->where('subscription_end_timestamp', '<=', now()->addHours(self::RENEWAL_LOOKAHEAD_HOURS))
            ->chunkById(100, function ($subscriptions) use (&$counts) {
                foreach ($subscriptions as $subscription) {
                    $counts[$this->reconcile($subscription)]++;
                }
            });

        return $counts;
    }

    /**
     * Una suscripción premium que vence (o venció): 'renewed', 'expired' o
     * 'unchanged' (todavía vigente, o Google no respondió).
     */
    public function reconcile(Subscription $subscription): string
    {
        $end = $subscription->subscription_end_timestamp;
        if ((int) $subscription->plan_id !== 2 || ! $end) {
            return 'unchanged';
        }

        $payment = $subscription->payment;
        $token = $payment?->method === 'google_play' ? ($payment->metadata['purchase_token'] ?? null) : null;

        if (! $token) {
            if ($end->isPast()) {
                $this->expire($subscription);

                return 'expired';
            }

            return 'unchanged';
        }

        try {
            $google = $this->play->subscription($token);
        } catch (GooglePlayException $e) {
            Log::warning('No se pudo consultar la renovación en Google Play', ['subscription' => $subscription->id, 'error' => $e->getMessage()]);
            if ($end->lt(now()->subDays(self::GOOGLE_DOWN_GRACE_DAYS))) {
                $this->expire($subscription);

                return 'expired';
            }

            return 'unchanged';
        }

        if ($google->grantsAccess() && $google->expiresAt && $google->expiresAt->isFuture()) {
            if ($google->expiresAt->gt($end)) {
                $this->recordRenewal($subscription, $payment, $google->expiresAt, \App\Support\PlayPlans::isAnnual($google->basePlanId), \App\Support\PlayPlans::isHousehold($google->basePlanId));

                return 'renewed';
            }

            return 'unchanged';
        }

        if ($end->isPast() || ! $google->grantsAccess()) {
            $this->expire($subscription);

            return 'expired';
        }

        return 'unchanged';
    }

    /**
     * Al pedir la suscripción desde la app: si ya venció por fecha, se resuelve
     * en el momento (a Google se le pregunta como mucho cada 10 minutos).
     */
    public function reconcileIfLapsed(?Subscription $subscription): void
    {
        $end = $subscription?->subscription_end_timestamp;
        if (! $subscription || (int) $subscription->plan_id !== 2 || ! $end || $end->isFuture()) {
            return;
        }
        if (Cache::add("subscription_reconcile_{$subscription->id}", true, now()->addMinutes(10))) {
            $this->reconcile($subscription);
            $subscription->refresh();
        }
    }

    private function recordRenewal(Subscription $subscription, Payment $payment, \DateTimeInterface $expiresAt, bool $annual, bool $household = false): void
    {
        $plan = Plan::find(2);
        Payment::create([
            'user_id' => $subscription->user_id,
            // El plan hogar cuesta como dos cuentas.
            'amount' => ($household ? 2 : 1) * ($annual ? ($plan?->price_per_year ?? 0) : ($plan?->price_per_month ?? 0)),
            'type' => 'transaction',
            'method' => 'google_play',
            'metadata' => array_merge($payment->metadata ?? [], [
                'source' => 'google_play_renewal',
                'expires_at' => \Carbon\CarbonImmutable::instance($expiresAt)->toIso8601String(),
            ]),
        ]);
        $subscription->update(['subscription_end_timestamp' => $expiresAt]);
    }

    private function expire(Subscription $subscription): void
    {
        if ($subscription->user) {
            PremiumService::cancelUserPlan($subscription->user);
        }
    }
}
