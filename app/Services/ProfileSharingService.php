<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Compartir un perfil con otra cuenta (por ejemplo, el perfil de un hijo con
 * el otro padre). El dueño genera un código; quien lo ingresa ve el perfil al
 * escanear y puede editar sus restricciones. El dueño puede sacarlo cuando
 * quiera y quien se unió puede salir.
 */
class ProfileSharingService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** Sin letras que se confunden (0/O, 1/I/L). */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function invite(Profile $profile): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (Profile::where('share_token', $code)->exists());

        $profile->share_token = $code;
        $profile->save();

        return $code;
    }

    public function revoke(Profile $profile): void
    {
        $profile->share_token = null;
        $profile->save();
    }

    public function join(User $user, string $code): Profile
    {
        $profile = Profile::where('share_token', self::normalize($code))->first();
        if (! $profile) {
            throw new InvalidArgumentException('El código no es válido o ya no está activo');
        }
        if ((int) $profile->owner_id === (int) $user->id || (int) $profile->user_id === (int) $user->id) {
            throw new InvalidArgumentException('Este perfil ya es tuyo');
        }

        $profile->sharedUsers()->syncWithoutDetaching([$user->id => ['can_edit' => true]]);
        app(GroupService::class)->addToHome($user, $profile->id);

        return $profile;
    }

    /** Quien veía el perfil lo saca de su hogar: se le avisa a la persona dueña. */
    public function leave(User $user, Profile $profile): void
    {
        app(GroupService::class)->forget($user, $profile->id);
        if ($profile->sharedUsers()->detach($user->id) && $profile->owner_id) {
            $this->notifications->send(
                (int) $profile->owner_id,
                'family_left',
                "{$user->name} te quitó de su hogar",
                'Ya no ve tu perfil ni te tiene en cuenta al escanear. Si fue un error, te puede volver a agregar.',
                ['user_id' => $user->id],
            );
        }
    }

    /** La persona dueña deja de compartir su perfil con alguien: se le avisa a quien lo veía. */
    public function removeMember(Profile $profile, int $userId): void
    {
        if ($member = User::find($userId)) {
            app(GroupService::class)->forget($member, $profile->id);
        }
        if ($profile->sharedUsers()->detach($userId)) {
            $owner = $profile->owner_id ? User::find($profile->owner_id) : null;
            $name = $owner?->name ?? $profile->name;
            $this->notifications->send(
                $userId,
                'family_left',
                "{$name} salió de tu hogar",
                "Ya no ves el perfil de {$profile->name} ni se tiene en cuenta al escanear.",
                ['user_id' => $owner?->id, 'profile_id' => $profile->id],
            );
        }
    }

    /** @return array<int, array{id: int, name: string}> */
    public function members(Profile $profile): array
    {
        return $profile->sharedUsers()->orderBy('name')->get(['users.id', 'users.name'])
            ->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])
            ->values()
            ->all();
    }

    public function canEdit(User $user, Profile $profile): bool
    {
        if ((int) $profile->owner_id === (int) $user->id) {
            return true;
        }

        return DB::table('profile_user')->where('profile_id', $profile->id)->where('user_id', $user->id)->where('can_edit', true)->exists();
    }

    public static function normalize(string $code): string
    {
        return Str::upper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}
