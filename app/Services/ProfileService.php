<?php

namespace App\Services;

use App\Support\CustomTerms;

use App\Exceptions\MainProfileDeletionException;
use App\Models\Profile;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ProfileService
{
    public function getAuthUserProfiles(): Collection
    {
        if (! Auth::check()) {
            return collect();
        }

        // Los propios primero (el principal arriba) y después los compartidos por otras cuentas.
        $profiles = Auth::user()->visibleProfiles()
            ->with(['ingredients' => function ($query) {
                $query->select('ingredients.id', 'ingredients.name', 'ingredients.icon', 'ingredients.is_group', 'ingredients.aliases');
            }, 'owner:id,name'])
            ->withCount('sharedUsers')
            ->get(['id', 'name', 'avatar', 'avatar_color', 'user_id', 'owner_id', 'is_main', 'share_token', 'created_at', 'updated_at'])
            ->sortBy(fn (Profile $profile) => [(int) $profile->owner_id !== (int) Auth::id(), ! $profile->is_main, $profile->id])
            ->values();

        return $profiles->map(fn (Profile $profile) => $this->payload($profile))->values();
    }

    /** Lo que ven las apps de un perfil: datos, foto y restricciones. */
    public function payload(Profile $profile): array
    {
        $ingredientIds = $profile->ingredients
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        return [
            'id' => $profile->id,
            'name' => $profile->name,
            'avatar' => $profile->avatar,
            'avatar_url' => $profile->avatar_url,
            'avatar_color' => $profile->avatar_color,
            'user_id' => $profile->owner_id ?? $profile->user_id,
            'owner_id' => $profile->owner_id ?? $profile->user_id,
            'is_main' => (bool) $profile->is_main,
            // Compartir: si es de otra cuenta, quién es el dueño; si es propio, con cuántos está compartido.
            'shared' => Auth::check() && (int) ($profile->owner_id ?? $profile->user_id) !== (int) Auth::id(),
            'owner_name' => Auth::check() && (int) ($profile->owner_id ?? $profile->user_id) !== (int) Auth::id() ? $profile->owner?->name : null,
            'shared_with_count' => (int) ($profile->shared_users_count ?? $profile->sharedUsers()->count()),
            'created_at' => $profile->created_at,
            'updated_at' => $profile->updated_at,
            'ingredients' => $profile->ingredients->values(),
            'ingredient_ids' => $ingredientIds,
            // Hoy no cuenta al escanear: no es el perfil propio ni está en un grupo activo.
            'hidden' => Auth::check() && in_array((int) $profile->id, Auth::user()->hiddenProfileIds(), true),
            // Es la persona de otra cuenta (vinculada): se le pueden mandar cosas ("Mirá esto").
            'has_account' => (bool) $profile->is_main && Auth::check() && (int) $profile->owner_id !== (int) Auth::id(),
            // En qué grupos de esta cuenta está (Hogar, grupos y eventos vigentes).
            'group_ids' => Auth::check() ? DB::table('group_profile')
                ->join('groups', 'groups.id', '=', 'group_profile.group_id')
                ->where('groups.owner_id', Auth::id())
                ->where('group_profile.profile_id', $profile->id)
                ->where(fn ($q) => $q->whereNull('groups.ends_at')->orWhere('groups.ends_at', '>', now()))
                ->pluck('groups.id')->map(fn ($id) => (int) $id)->values()->all() : [],
            // Lo que evita y no está en la lista: se busca por nombre en el envase.
            'custom_terms' => array_values($profile->custom_terms ?? []),
            // Las restricciones que toleran trazas ("puede contener"): id => 1.
            'ingredient_care' => (object) $profile->ingredients
                ->filter(fn ($ingredient) => (int) ($ingredient->pivot?->care ?? 0) > 0)
                ->mapWithKeys(fn ($ingredient) => [(int) $ingredient->id => (int) $ingredient->pivot->care])
                ->all(),
        ];
    }

    public function store(array $data): Profile
    {
        $repeatedName = Profile::where(function ($query) {
            $query->where('owner_id', Auth::id())
                ->orWhere('user_id', Auth::id());
        })->where('name', $data['name'])->exists();

        if ($repeatedName) {
            throw new Exception('Ya tenés un perfil con ese nombre');
        }

        return DB::transaction(function () use ($data) {
            $profile = new Profile();
            $profile->name = $data['name'];
            $profile->avatar = $data['avatar'] ?? null;
            $profile->avatar_color = $data['avatar_color'] ?? null;
            $profile->user_id = Auth::id();
            $profile->owner_id = Auth::id();
            $profile->save();

            $profile->ingredients()->attach($data['ingredients'] ?? []);
            // Una persona nueva sin cuenta: entra a Personas y al Hogar.
            app(GroupService::class)->addToHome(Auth::user(), $profile->id);

            return $profile;
        });
    }

    public function update(int $id, array $data): Profile
    {
        $profile = Profile::with('ingredients')->findOrFail($id);
        $isOwner = (int) $profile->owner_id === (int) Auth::id();
        if (! $isOwner) {
            // Quien recibió el perfil compartido solo edita las restricciones.
            abort_unless(app(ProfileSharingService::class)->canEdit(Auth::user(), $profile), 404);
            $data = array_intersect_key($data, ['ingredients' => true, 'care' => true, 'custom_terms' => true]);
        }

        $before = $profile->ingredients->pluck('id')->map(fn ($id) => (int) $id)->all();
        $termsBefore = array_values($profile->custom_terms ?? []);

        $saved = DB::transaction(function () use ($profile, $data) {
            if (array_key_exists('name', $data)) {
                $profile->name = $data['name'];
            }

            if (array_key_exists('avatar_color', $data)) {
                $profile->avatar_color = $data['avatar_color'];
            }

            if (array_key_exists('custom_terms', $data)) {
                $profile->custom_terms = CustomTerms::clean($data['custom_terms']);
            }

            $profile->save();

            if (array_key_exists('ingredients', $data)) {
                // care: 0 = estricto (tampoco "puede contener"), 1 = tolera trazas.
                $care = $data['care'] ?? [];
                $profile->ingredients()->sync(collect($data['ingredients'] ?? [])
                    ->mapWithKeys(fn ($id) => [(int) $id => ['care' => (int) ($care[$id] ?? 0)]])
                    ->all());
            } elseif (array_key_exists('care', $data)) {
                foreach ($data['care'] as $id => $level) {
                    $profile->ingredients()->updateExistingPivot((int) $id, ['care' => (int) $level]);
                }
            }

            return $profile->load('ingredients');
        });

        // A quienes tienen agregado este perfil: cambió lo que no puede comer.
        app(ProfileChangeNotifier::class)->changed($saved, Auth::user(), $before, $termsBefore);

        return $saved;
    }

    public function destroy(int $id): void
    {
        $profile = $this->findOwned($id);

        if ($profile->is_main) {
            throw new MainProfileDeletionException();
        }

        DB::transaction(function () use ($profile) {
            $profile->ingredients()->detach();
            $profile->delete();
        });

        app(ProfileAvatarService::class)->deleteFile($profile->avatar);
    }

    private function findOwned(int $id): Profile
    {
        return Profile::with('ingredients')
            ->where('owner_id', Auth::id())
            ->findOrFail($id);
    }
}
