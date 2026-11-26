<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Profile;
use App\Models\User;
use App\Support\PlayPlans;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plan hogar: al precio de dos cuentas, premium para quien paga y para hasta 3
 * personas con cuenta que elige dentro de su grupo Hogar. Quien sale del Hogar
 * (o se desvincula) pierde ese premium; si quien paga deja el plan hogar, los
 * lugares dejan de dar premium (vuelven si lo retoma).
 */
class HouseholdPlanService
{
    public const SEATS = 3;

    public function __construct(private readonly NotificationService $notifications) {}

    /** Paga el plan hogar y está vigente. */
    public function isPayer(User $user): bool
    {
        if (! $user->hasPaidPremium()) {
            return false;
        }
        $payment = $user->subscription?->payment ?? $user->subscription()->with('payment')->first()?->payment;

        return PlayPlans::isHousehold($payment?->metadata['base_plan_id'] ?? null);
    }

    /** Quién le da premium a esta cuenta con su plan hogar (si alguien lo hace). */
    public function coveredBy(User $user): ?User
    {
        $seat = DB::table('household_seats')->where('user_id', $user->id)->first();
        if (! $seat) {
            return null;
        }
        $payer = User::find($seat->payer_id);
        if (! $payer || ! $this->isPayer($payer) || ! in_array((int) $user->id, $this->homeAccountIds($payer), true)) {
            return null;
        }

        return $payer;
    }

    /** Lo que ve la pantalla del plan: lugares ocupados, a quiénes se les puede dar y quién me cubre. */
    public function summary(User $user): array
    {
        $candidates = $this->homeAccounts($user);
        $seatIds = DB::table('household_seats')->where('payer_id', $user->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $coveredBy = $this->coveredBy($user);

        return [
            'is_payer' => $this->isPayer($user),
            'max_seats' => self::SEATS,
            'seat_user_ids' => array_values(array_intersect($seatIds, array_column($candidates, 'user_id'))),
            // Las cuentas del Hogar; `taken` si ya tienen el lugar en el plan hogar de otra persona.
            'candidates' => $candidates,
            'covered_by' => $coveredBy ? ['id' => $coveredBy->id, 'name' => $coveredBy->name] : null,
        ];
    }

    /** Quien paga elige a quiénes (hasta 3) del Hogar les da premium. */
    public function setSeats(User $payer, array $userIds): void
    {
        if (! $this->isPayer($payer)) {
            throw ValidationException::withMessages(['user_ids' => 'Para dar lugares necesitás el plan hogar.']);
        }
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (count($userIds) > self::SEATS) {
            throw ValidationException::withMessages(['user_ids' => 'El plan hogar incluye '.self::SEATS.' personas además de vos.']);
        }
        $home = $this->homeAccountIds($payer);
        if (array_diff($userIds, $home)) {
            throw ValidationException::withMessages(['user_ids' => 'Solo podés elegir personas con cuenta que estén en tu Hogar.']);
        }
        $takenElsewhere = DB::table('household_seats')->whereIn('user_id', $userIds)->where('payer_id', '!=', $payer->id)->pluck('user_id')->all();
        if ($takenElsewhere) {
            $name = User::whereIn('id', $takenElsewhere)->value('name');
            throw ValidationException::withMessages(['user_ids' => "{$name} ya tiene premium por el plan hogar de otra persona."]);
        }

        $before = DB::table('household_seats')->where('payer_id', $payer->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        DB::transaction(function () use ($payer, $userIds) {
            DB::table('household_seats')->where('payer_id', $payer->id)->whereNotIn('user_id', $userIds ?: [0])->delete();
            foreach ($userIds as $id) {
                DB::table('household_seats')->insertOrIgnore(['payer_id' => $payer->id, 'user_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        foreach (array_diff($userIds, $before) as $id) {
            $this->notifications->send($id, 'household_seat', "{$payer->name} te dio premium con su plan hogar", 'Ya tenés todas las funciones premium mientras estés en su Hogar.', ['user_id' => $payer->id]);
        }
        foreach (array_diff($before, $userIds) as $id) {
            $this->notifySeatLost($payer, $id);
        }
    }

    /** Salieron del Hogar de quien paga: si ocupaban un lugar, lo pierden. */
    public function leftHome(User $payer, array $profileIds): void
    {
        $owners = Profile::whereIn('id', $profileIds)->where('is_main', true)->pluck('owner_id')->map(fn ($id) => (int) $id)->all();
        if (! $owners) {
            return;
        }
        $seated = DB::table('household_seats')->where('payer_id', $payer->id)->whereIn('user_id', $owners)->pluck('user_id')->all();
        DB::table('household_seats')->where('payer_id', $payer->id)->whereIn('user_id', $seated)->delete();
        foreach ($seated as $id) {
            $this->notifySeatLost($payer, (int) $id);
        }
    }

    private function notifySeatLost(User $payer, int $userId): void
    {
        $this->notifications->send($userId, 'household_seat_lost', "Ya no tenés premium por el plan hogar de {$payer->name}", 'Podés seguir usando ophi gratis o pasarte a premium cuando quieras.', ['user_id' => $payer->id]);
    }

    /**
     * Las cuentas cuyo perfil principal está en el Hogar de esta cuenta.
     *
     * @return array<int, array{user_id: int, name: string, profile_id: int, taken: bool}>
     */
    private function homeAccounts(User $user): array
    {
        $homeId = Group::where('owner_id', $user->id)->where('kind', Group::HOME)->value('id');
        if (! $homeId) {
            return [];
        }
        $visible = $user->visibleProfiles()->pluck('profiles.id');
        $profiles = Profile::with('owner:id,name')
            ->whereIn('id', DB::table('group_profile')->where('group_id', $homeId)->pluck('profile_id'))
            ->whereIn('id', $visible)
            ->where('is_main', true)
            ->where('owner_id', '!=', $user->id)
            ->get();
        $takenElsewhere = DB::table('household_seats')->whereIn('user_id', $profiles->pluck('owner_id'))->where('payer_id', '!=', $user->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return $profiles->map(fn (Profile $p) => [
            'user_id' => (int) $p->owner_id,
            'name' => $p->owner?->name ?? $p->name,
            'profile_id' => (int) $p->id,
            'taken' => in_array((int) $p->owner_id, $takenElsewhere, true),
        ])->values()->all();
    }

    /** @return array<int, int> */
    private function homeAccountIds(User $user): array
    {
        return array_column($this->homeAccounts($user), 'user_id');
    }
}
