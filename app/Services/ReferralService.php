<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PremiumGrant;
use App\Models\Referral;
use App\Models\User;
use App\Services\GooglePlay\GooglePlayClient;
use App\Services\GooglePlay\GooglePlayException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Referidos: una cuenta nueva que se registra con el código de otra recibe un
 * mes de premium, y quien la invitó también. El código es largo y al azar
 * (no se puede adivinar), solo se usa al crear la cuenta y cada email lo usa
 * una sola vez, aunque borre la cuenta y la vuelva a crear.
 *
 * Cuántas veces sirve el código depende de quien invita:
 * - sin premium pago (gratis, prueba, o premium de regalo o promoción): 2 en total;
 * - plan mensual pago: 6 por año, intercalados con los meses pagos (un mes
 *   pago, uno gratis, uno pago...) corriendo el cobro en Google Play;
 * - plan anual pago: 3 por año, seguidos, corriendo la renovación anual.
 * Con el límite alcanzado, el código deja de servir (nadie recibe el mes).
 */
class ReferralService
{
    public const REWARD_DAYS = 30;
    public const FREE_LIMIT = 2;
    public const MONTHLY_LIMIT = 6;
    public const ANNUAL_LIMIT = 3;
    public const CODE_LENGTH = 16;
    // Sin 0/O, 1/I/L: no se confunden al leerlos. 31^16 ≈ 7·10^23 códigos posibles.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly PremiumGrantService $grants,
        private readonly NotificationService $notifications,
        private readonly GooglePlayClient $play,
    ) {}

    /** El código de referidos de la cuenta; se crea la primera vez que se pide. */
    public function codeFor(User $user): string
    {
        if ($user->referral_code && self::normalize($user->referral_code) === $user->referral_code) {
            return $user->referral_code;
        }

        do {
            $code = collect(range(1, self::CODE_LENGTH))
                ->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])
                ->implode('');
        } while (User::where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /** "ABCD2345EFGH6789" → "ABCD-2345-EFGH-6789". */
    public static function display(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /** Lo escrito, sin espacios ni guiones y en mayúsculas; null si no puede ser un código. */
    public static function normalize(string $input): ?string
    {
        $code = Str::upper(preg_replace('/[^A-Za-z0-9]+/', '', $input) ?? '');
        $valid = strlen($code) === self::CODE_LENGTH && strspn($code, self::ALPHABET) === self::CODE_LENGTH;

        return $valid ? $code : null;
    }

    public function referrerFor(string $input): ?User
    {
        $code = self::normalize($input);

        return $code ? User::where('referral_code', $code)->first() : null;
    }

    /**
     * El email, de forma que las variantes de una misma casilla den lo mismo:
     * sin mayúsculas ni "+algo", y en Gmail sin puntos.
     */
    public static function emailHash(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', Str::lower(trim($email)), 2), 2, '');
        $local = explode('+', $local, 2)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return hash('sha256', $local.'@'.$domain);
    }

    /**
     * Cómo paga premium la cuenta: 'monthly' o 'annual' con Google Play, o
     * 'free' (sin premium, o premium de prueba, de regalo o dado a mano).
     */
    public function plan(User $user): string
    {
        $user->unsetRelation('subscription');
        if (! $user->hasPaidPremium() || $user->subscription?->payment?->method !== 'google_play') {
            return 'free';
        }
        $latest = Payment::where('user_id', $user->id)->where('method', 'google_play')->orderByDesc('id')->first();
        if (! $latest || $latest->type === 'trial') {
            return 'free';
        }
        $annual = config('services.google_play.annual_base_plan_id');

        return $annual && ($latest->metadata['base_plan_id'] ?? null) === $annual ? 'annual' : 'monthly';
    }

    public static function limitFor(string $plan): int
    {
        return match ($plan) {
            'monthly' => self::MONTHLY_LIMIT,
            'annual' => self::ANNUAL_LIMIT,
            default => self::FREE_LIMIT,
        };
    }

    /** Invitaciones que ya cuentan para el límite: de por vida sin pagar, del último año pagando. */
    public function used(User $user, ?string $plan = null): int
    {
        $query = Referral::where('referrer_id', $user->id)->where('referrer_rewarded', true);
        if (($plan ?? $this->plan($user)) !== 'free') {
            $query->where('created_at', '>=', now()->subYear());
        }

        return $query->count();
    }

    public function remaining(User $user): int
    {
        $plan = $this->plan($user);

        return max(0, self::limitFor($plan) - $this->used($user, $plan));
    }

    /** Por qué no se puede registrar ese email con ese código, o null si se puede. */
    public function problemWith(?User $referrer, string $email): ?string
    {
        if (! $referrer) {
            return 'No encontramos ese código de invitación. Revisalo o registrate sin código.';
        }
        if (Referral::where('email_hash', self::emailHash($email))->exists()) {
            return 'Este email ya usó un código de invitación.';
        }
        if ($this->remaining($referrer) <= 0) {
            return 'Ese código ya alcanzó su límite de invitaciones.';
        }

        return null;
    }

    /**
     * La cuenta recién creada se registró con el código: un mes para ella
     * (arranca ya) y otro para quien invitó. Devuelve null si mientras tanto
     * el código llegó a su límite.
     */
    public function credit(User $newUser, User $referrer): ?Referral
    {
        $referral = DB::transaction(function () use ($newUser, $referrer) {
            User::whereKey($referrer->id)->lockForUpdate()->first();
            if ($this->problemWith($referrer, $newUser->email) !== null) {
                return null;
            }
            $referral = Referral::create([
                'referrer_id' => $referrer->id,
                'referred_id' => $newUser->id,
                'email_hash' => self::emailHash($newUser->email),
                'referrer_rewarded' => true,
            ]);
            $this->grants->give($newUser, self::REWARD_DAYS, 'referred', $referral->id);
            $this->grants->active($newUser, false);
            $this->grants->give($referrer, self::REWARD_DAYS, 'referrer', $referral->id);

            return $referral;
        });
        if (! $referral) {
            return null;
        }

        $this->notifications->send($newUser->id, 'referral_reward', 'Tenés 1 mes de premium de regalo', "Por registrarte con el código de {$referrer->name}.");
        $plan = $this->plan($referrer);
        $this->applyPending($referrer);
        $how = match ($plan) {
            'monthly' => 'Se aplica después de tu mes pago: un mes pago, un mes gratis.',
            'annual' => 'Tu próxima renovación anual se corre un mes.',
            default => 'Ya lo tenés activo.',
        };
        if ($plan === 'free' && $referrer->hasPaidPremium()) {
            $how = 'Arranca cuando termine el premium que tenés ahora.';
        }
        $this->notifications->send($referrer->id, 'referral_reward', 'Ganaste 1 mes de premium', "{$newUser->name} se registró con tu código. {$how}");

        return $referral;
    }

    /**
     * Quien paga premium recibe sus meses corriendo el cobro en Google Play:
     * con el plan mensual, de a uno y solo después de un mes pago (así quedan
     * intercalados); con el anual, todos seguidos antes de la renovación.
     * Lo que no se pudo aplicar (Google no respondió) se reintenta cada hora.
     */
    public function applyPending(User $user): int
    {
        $plan = $this->plan($user);
        if ($plan === 'free') {
            return 0;
        }
        $applied = 0;
        $pending = PremiumGrant::where('user_id', $user->id)->whereNull('starts_at')->orderBy('id')->get();
        foreach ($pending as $grant) {
            if ($plan === 'monthly' && $this->inFreeMonth($user)) {
                break;
            }
            if (! $this->defer($user, $grant)) {
                break;
            }
            $applied++;
        }

        return $applied;
    }

    /** La tarea periódica: los meses pendientes de quienes pagan premium. */
    public function applyAllPending(): int
    {
        $applied = 0;
        $userIds = PremiumGrant::whereNull('starts_at')->distinct()->pluck('user_id');
        foreach (User::whereIn('id', $userIds)->get() as $user) {
            $applied += $this->applyPending($user);
        }

        return $applied;
    }

    /** Está en un mes de regalo que corrió el cobro (todavía no volvió a pagar). */
    private function inFreeMonth(User $user): bool
    {
        return PremiumGrant::where('user_id', $user->id)->whereNotNull('deferred_at')->where('ends_at', '>', now())->exists();
    }

    private function defer(User $user, PremiumGrant $grant): bool
    {
        $subscription = $user->subscription()->with('payment')->first();
        $token = $subscription?->payment?->metadata['purchase_token'] ?? null;
        if (! $token) {
            return false;
        }

        try {
            $newExpiry = $this->play->defer($token, $grant->days);
        } catch (GooglePlayException $e) {
            Log::warning('No se pudo correr el cobro en Google Play por un referido', ['user' => $user->id, 'grant' => $grant->id, 'error' => $e->getMessage()]);

            return false;
        }

        $previousEnd = $subscription->subscription_end_timestamp ?? now();
        $grant->update(['starts_at' => $previousEnd, 'ends_at' => $newExpiry, 'deferred_at' => now()]);
        // Así la renovación no confunde el corrimiento con un cobro.
        $subscription->update(['subscription_end_timestamp' => $newExpiry]);

        return true;
    }

    /** @return array<string, mixed> */
    public function summary(User $user): array
    {
        $plan = $this->plan($user);
        $code = $this->codeFor($user);
        $next = PremiumGrant::where('user_id', $user->id)->whereNotNull('deferred_at')->where('ends_at', '>', now())->orderBy('starts_at')->first();

        return [
            'code' => self::display($code),
            'share_url' => url('/invitar/'.$code),
            'plan' => $plan,
            'limit' => self::limitFor($plan),
            // 'lifetime': el límite es para siempre; 'year': se renueva a los 12 meses de cada invitación.
            'limit_period' => $plan === 'free' ? 'lifetime' : 'year',
            'used' => $this->used($user, $plan),
            'remaining' => max(0, self::limitFor($plan) - $this->used($user, $plan)),
            'invited_count' => Referral::where('referrer_id', $user->id)->count(),
            'pending_months' => PremiumGrant::where('user_id', $user->id)->whereNull('starts_at')->count(),
            // El próximo mes gratis ya aplicado en Google Play (quien paga).
            'free_month' => $next ? ['starts_at' => $next->starts_at?->toIso8601String(), 'ends_at' => $next->ends_at?->toIso8601String()] : null,
            'reward_days' => self::REWARD_DAYS,
        ];
    }
}
