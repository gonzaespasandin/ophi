<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Los grupos de personas de una cuenta. El Hogar existe siempre (se crea solo,
 * no se borra) y es donde entra cada persona nueva; los grupos quedan hasta
 * borrarlos y los eventos vencen en su fecha de fin. Al escanear cuenta el
 * perfil propio más las personas de los grupos activos (User::scanProfiles).
 */
class GroupService
{
    public const MAX_GROUPS = 20;
    public const MAX_EVENT_DAYS = 365;

    public function home(User $user): Group
    {
        return Group::firstOrCreate(['owner_id' => $user->id, 'kind' => Group::HOME], ['name' => 'Hogar', 'is_active' => true]);
    }

    /** Los grupos vigentes: el Hogar primero, después los grupos y los eventos por fecha. */
    public function list(User $user): Collection
    {
        $this->home($user);
        $visible = $this->peopleIds($user);

        return Group::with('profiles:profiles.id')
            ->where('owner_id', $user->id)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->get()
            ->sortBy(fn (Group $g) => [$g->isHome() ? 0 : ($g->kind === Group::GROUP ? 1 : 2), $g->ends_at?->timestamp ?? 0, $g->id])
            ->values()
            ->map(fn (Group $group) => $this->payload($group, $visible));
    }

    public function payload(Group $group, ?array $visible = null): array
    {
        $visible ??= $this->peopleIds($group->owner);
        $ids = $group->profiles->pluck('id')->map(fn ($id) => (int) $id)->intersect($visible)->values()->all();

        return [
            'id' => $group->id,
            'name' => $group->name,
            'kind' => $group->kind,
            'ends_at' => $group->ends_at?->toIso8601String(),
            'is_active' => (bool) $group->is_active,
            'profile_ids' => $ids,
            'deletable' => ! $group->isHome(),
        ];
    }

    public function create(User $user, array $data): Group
    {
        if (Group::where('owner_id', $user->id)->count() >= self::MAX_GROUPS) {
            throw ValidationException::withMessages(['name' => 'Ya tenés '.self::MAX_GROUPS.' grupos: borrá alguno para crear otro.']);
        }
        $kind = $data['kind'] ?? Group::GROUP;
        $endsAt = $kind === Group::EVENT ? $this->eventEnd($data['ends_at'] ?? null) : null;
        $ids = $this->checkedPeople($user, $data['profile_ids'] ?? []);

        return DB::transaction(function () use ($user, $data, $kind, $endsAt, $ids) {
            $group = Group::create(['owner_id' => $user->id, 'name' => trim($data['name']), 'kind' => $kind, 'ends_at' => $endsAt, 'is_active' => (bool) ($data['is_active'] ?? true)]);
            $group->profiles()->sync($ids);

            return $group->load('profiles:profiles.id');
        });
    }

    public function update(User $user, Group $group, array $data): Group
    {
        $this->assertOwn($user, $group);
        if (array_key_exists('name', $data) && ! $group->isHome()) {
            $group->name = trim($data['name']);
        }
        if (array_key_exists('ends_at', $data) && $group->kind === Group::EVENT) {
            $group->ends_at = $this->eventEnd($data['ends_at']);
        }
        if (array_key_exists('is_active', $data)) {
            $group->is_active = (bool) $data['is_active'];
        }
        $group->save();
        if (array_key_exists('profile_ids', $data)) {
            $ids = $this->checkedPeople($user, $data['profile_ids'] ?? []);
            $removed = $group->isHome() ? $group->profiles()->pluck('profiles.id')->diff($ids)->all() : [];
            $group->profiles()->sync($ids);
            if ($removed) {
                app(HouseholdPlanService::class)->leftHome($user, $removed);
            }
        }

        return $group->load('profiles:profiles.id');
    }

    public function delete(User $user, Group $group): void
    {
        $this->assertOwn($user, $group);
        if ($group->isHome()) {
            throw ValidationException::withMessages(['group' => 'El Hogar no se puede borrar.']);
        }
        $group->delete();
    }

    /** El selector del escáner: quedan activos estos grupos y los demás no. */
    public function setActive(User $user, array $ids): void
    {
        $ids = array_map('intval', $ids);
        Group::where('owner_id', $user->id)->update(['is_active' => DB::raw('0')]);
        if ($ids) {
            Group::where('owner_id', $user->id)->whereIn('id', $ids)->update(['is_active' => true]);
        }
    }

    /** Alguien nuevo en Personas entra al Hogar. */
    public function addToHome(User $user, int $profileId): void
    {
        $this->home($user)->profiles()->syncWithoutDetaching([$profileId]);
    }

    /** Alguien dejó de estar en Personas (se fue o lo sacaron): sale de todos los grupos. */
    public function forget(User $user, int $profileId): void
    {
        $groupIds = Group::where('owner_id', $user->id)->pluck('id');
        $wasHome = DB::table('group_profile')->whereIn('group_id', $groupIds)->where('profile_id', $profileId)
            ->where('group_id', Group::where('owner_id', $user->id)->where('kind', Group::HOME)->value('id'))->exists();
        DB::table('group_profile')->whereIn('group_id', $groupIds)->where('profile_id', $profileId)->delete();
        if ($wasHome) {
            app(HouseholdPlanService::class)->leftHome($user, [$profileId]);
        }
    }

    /** Los eventos que ya terminaron se borran solos. */
    public function purgeExpired(): int
    {
        return Group::where('kind', Group::EVENT)->where('ends_at', '<=', now())->delete();
    }

    /**
     * Las personas de la cuenta (Personas): los perfiles que ve, menos su perfil principal.
     *
     * @return array<int, int>
     */
    public function peopleIds(User $user): array
    {
        return $user->visibleProfiles()
            ->where(fn ($q) => $q->where('profiles.owner_id', '!=', $user->id)->orWhereNull('profiles.owner_id')->orWhere('profiles.is_main', false))
            ->pluck('profiles.id')->map(fn ($id) => (int) $id)->all();
    }

    private function checkedPeople(User $user, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $unknown = array_diff($ids, $this->peopleIds($user));
        if ($unknown) {
            throw ValidationException::withMessages(['profile_ids' => 'Alguna de esas personas no está entre las tuyas.']);
        }

        return $ids;
    }

    private function eventEnd(?string $value): \Carbon\CarbonInterface
    {
        if (! $value) {
            throw ValidationException::withMessages(['ends_at' => 'Un evento necesita una fecha de fin.']);
        }
        $end = \Carbon\Carbon::parse($value);
        if ($end->isPast()) {
            throw ValidationException::withMessages(['ends_at' => 'La fecha de fin tiene que ser más adelante.']);
        }
        if ($end->gt(now()->addDays(self::MAX_EVENT_DAYS))) {
            throw ValidationException::withMessages(['ends_at' => 'Un evento dura como mucho un año: para algo fijo, creá un grupo.']);
        }

        return $end;
    }

    private function assertOwn(User $user, Group $group): void
    {
        abort_unless((int) $group->owner_id === (int) $user->id, 404);
    }
}
