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
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly PremiumGrantService $grants) {}

    public function codeFor(User $user): string
    {
        if ($user->referral_code) {
            return $user->referral_code;
        }

        do {
            $code = collect(range(1, 8))->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])->implode('');
        } while (User::where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /** @return array<string, mixed> */
    public function summary(User $user): array
    {
        return [
            'code' => $this->codeFor($user),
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
        $referrer = User::where('referral_code', Str::upper(trim($code)))->first();
        if (! $referrer) {
            throw new \InvalidArgumentException('No encontramos ese código');
        }
        if ((int) $referrer->id === (int) $user->id) {
            throw new \InvalidArgumentException('Ese es tu propio código: compartilo con alguien más');
        }

        return DB::transaction(function () use ($user, $referrer) {
            $rewardReferrer = $this->rewardsThisYear($referrer) < self::MAX_REWARDS_PER_YEAR;
            $referral = Referral::create(['referrer_id' => $referrer->id, 'referred_id' => $user->id, 'referrer_rewarded' => $rewardReferrer]);
            $this->grants->give($user, self::REWARD_DAYS, 'referred', $referral->id);
            if ($rewardReferrer) {
                $this->grants->give($referrer, self::REWARD_DAYS, 'referrer', $referral->id);
            }

            return ['referral' => $referral, 'referrer_rewarded' => $rewardReferrer];
        });
    }

    private function rewardsThisYear(User $user): int
    {
        return Referral::where('referrer_id', $user->id)->where('referrer_rewarded', true)->where('created_at', '>=', now()->subYear())->count();
    }
}
