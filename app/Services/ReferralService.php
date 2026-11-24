<?php

namespace App\Services;

use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invitaciones: quien usa el código de otra cuenta en sus primeros días y
 * quien lo invitó reciben premium de regalo. Como el email no se verifica,
 * quien invita cobra el regalo hasta MAX_REWARDS_PER_YEAR veces por año.
 */
class ReferralService
{
    public const REWARD_DAYS = 30;
    public const REDEEM_WINDOW_DAYS = 30;
    public const MAX_REWARDS_PER_YEAR = 6;
    public const CODE_PATTERN = '/^[A-Z]{2}[0-9]{3}[A-Z]{3}$/';
    // Sin I ni O, que se confunden con 1 y 0.
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(private readonly PremiumGrantService $grants, private readonly NotificationService $notifications) {}

    /**
     * El código de la cuenta, "AA 000 AAA" (se guarda sin espacios): sirve para
     * vincular cuentas y también como invitación.
     */
    public function codeFor(User $user): string
    {
        if ($user->referral_code && preg_match(self::CODE_PATTERN, $user->referral_code)) {
            return $user->referral_code;
        }

        do {
            $code = $this->letters(2).str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT).$this->letters(3);
        } while (User::where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /** "AA000AAA" → "AA 000 AAA". */
    public static function display(string $code): string
    {
        return substr($code, 0, 2).' '.substr($code, 2, 3).' '.substr($code, 5);
    }

    /** Lo que escribió la persona, sin espacios ni guiones y en mayúsculas; null si no tiene la forma. */
    public static function normalize(string $input): ?string
    {
        $code = Str::upper(preg_replace('/[\s\-]+/', '', $input) ?? '');

        return preg_match(self::CODE_PATTERN, $code) ? $code : null;
    }

    public function userFor(string $input): ?User
    {
        $code = self::normalize($input);

        return $code ? User::where('referral_code', $code)->first() : null;
    }

    private function letters(int $count): string
    {
        return collect(range(1, $count))->map(fn () => self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)])->implode('');
    }

    /** @return array<string, mixed> */
    public function summary(User $user): array
    {
        return [
            'code' => self::display($this->codeFor($user)),
            'invited_count' => Referral::where('referrer_id', $user->id)->count(),
            'rewards_left_this_year' => max(0, self::MAX_REWARDS_PER_YEAR - $this->rewardsThisYear($user)),
            'can_redeem' => $this->redeemProblem($user) === null,
            'reward_days' => self::REWARD_DAYS,
            'redeem_window_days' => self::REDEEM_WINDOW_DAYS,
        ];
    }

    /** Por qué esta cuenta no puede usar un código, o null si puede. */
    public function redeemProblem(User $user): ?string
    {
        if (Referral::where('referred_id', $user->id)->exists()) {
            return 'Ya usaste un código de invitación';
        }
        if ($user->created_at && $user->created_at->lt(now()->subDays(self::REDEEM_WINDOW_DAYS))) {
            return 'El código se puede usar en los primeros '.self::REDEEM_WINDOW_DAYS.' días de la cuenta';
        }

        return null;
    }

    /**
     * @return array{referral: Referral, referrer_rewarded: bool}
     *
     * @throws \InvalidArgumentException con el mensaje para la persona
     */
    public function redeem(User $user, string $code): array
    {
        if ($problem = $this->redeemProblem($user)) {
            throw new \InvalidArgumentException($problem);
        }
        $referrer = $this->userFor($code);
        if (! $referrer) {
            throw new \InvalidArgumentException('No encontramos ese código');
        }
        if ((int) $referrer->id === (int) $user->id) {
            throw new \InvalidArgumentException('Ese es tu propio código: compartilo con alguien más');
        }

        return $this->credit($user, $referrer);
    }

    /**
     * Si la cuenta nueva todavía puede, cuenta como invitada por la otra (al
     * vincularse con su código, por ejemplo). Devuelve si se acreditó.
     */
    public function creditIfEligible(User $user, User $referrer): bool
    {
        if ((int) $user->id === (int) $referrer->id || $this->redeemProblem($user) !== null) {
            return false;
        }
        $this->credit($user, $referrer);

        return true;
    }

    /** @return array{referral: Referral, referrer_rewarded: bool} */
    private function credit(User $user, User $referrer): array
    {
        $result = DB::transaction(function () use ($user, $referrer) {
            $rewardReferrer = $this->rewardsThisYear($referrer) < self::MAX_REWARDS_PER_YEAR;
            $referral = Referral::create(['referrer_id' => $referrer->id, 'referred_id' => $user->id, 'referrer_rewarded' => $rewardReferrer]);
            $this->grants->give($user, self::REWARD_DAYS, 'referred', $referral->id);
            if ($rewardReferrer) {
                $this->grants->give($referrer, self::REWARD_DAYS, 'referrer', $referral->id);
            }

            return ['referral' => $referral, 'referrer_rewarded' => $rewardReferrer];
        });
        $days = self::REWARD_DAYS;
        $this->notifications->send($user->id, 'referral_reward', "Tenés {$days} días de premium de regalo", "Por sumarte con el código de {$referrer->name}.");
        if ($result['referrer_rewarded']) {
            $this->notifications->send($referrer->id, 'referral_reward', "Ganaste {$days} días de premium", "{$user->name} se sumó con tu código.");
        }

        return $result;
    }

    private function rewardsThisYear(User $user): int
    {
        return Referral::where('referrer_id', $user->id)->where('referrer_rewarded', true)->where('created_at', '>=', now()->subYear())->count();
    }
}
