<?php

namespace App\Services;

use App\Models\FamilyLinkRequest;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Vincular la cuenta de otra persona a la familia. Quien agrega ve el perfil
 * principal de la otra cuenta (lo sigue editando su dueño); la otra cuenta no
 * ve nada nuevo. Siempre con su permiso: con el código, la otra cuenta acepta
 * o rechaza; con una invitación, aceptarla ya es el permiso. Cuenta como un
 * perfil más: sin premium, la familia es solo la propia cuenta.
 */
class FamilyLinkService
{
    public const MAX_PROFILES = 10;

    public function __construct(
        private readonly ReferralService $referrals,
        private readonly NotificationService $notifications,
    ) {}

    /** Con el código de la otra cuenta: le llega la solicitud para aceptar o rechazar. */
    public function request(User $requester, string $code, string $via = 'code'): FamilyLinkRequest
    {
        $target = $this->referrals->userFor($code) ?? throw new FamilyLinkException('No encontramos ese código. Revisá que tenga la forma AA 000 AAA.');
        $this->assertCanLink($requester, $target);

        $pending = FamilyLinkRequest::where('requester_id', $requester->id)->where('target_id', $target->id)->where('status', 'pending')->first();
        if ($pending) {
            return $pending;
        }

        $request = FamilyLinkRequest::create(['requester_id' => $requester->id, 'target_id' => $target->id, 'via' => $via]);
        $this->notifications->send(
            $target->id,
            'link_request',
            "{$requester->name} quiere sumarte a su familia",
            'Si aceptás, va a ver tu perfil para escanear productos pensando en vos. Tu perfil lo seguís editando vos.',
            ['request_id' => $request->id, 'requester_name' => $requester->name],
        );

        return $request;
    }

    public function accept(User $target, int $requestId): FamilyLinkRequest
    {
        $request = $this->pendingFor($target, $requestId);
        $requester = $request->requester;
        $this->assertCanLink($requester, $target);
        $this->link($requester, $target);
        $request->update(['status' => 'accepted', 'responded_at' => now()]);
        $this->notifications->send($requester->id, 'link_accepted', "{$target->name} aceptó sumarse a tu familia", 'Ya ves su perfil en tu familia.', ['user_id' => $target->id]);
        $this->referrals->creditIfEligible($requester, $target);

        return $request;
    }

    public function reject(User $target, int $requestId): FamilyLinkRequest
    {
        $request = $this->pendingFor($target, $requestId);
        $request->update(['status' => 'rejected', 'responded_at' => now()]);
        $this->notifications->send($request->requester_id, 'link_rejected', "{$target->name} no aceptó sumarse a tu familia", 'Si fue un error, pueden volver a intentarlo.', ['user_id' => $target->id]);

        return $request;
    }

    /** Quién invita, para confirmar antes de aceptar la invitación. */
    public function inviter(string $code): ?User
    {
        return $this->referrals->userFor($code);
    }

    /** Aceptar la invitación de otra cuenta: esa cuenta pasa a ver el perfil de quien acepta. */
    public function acceptInvitation(User $target, string $code): User
    {
        $inviter = $this->inviter($code) ?? throw new FamilyLinkException('La invitación no es válida.');
        $this->assertCanLink($inviter, $target, invitation: true);
        $this->link($inviter, $target);
        FamilyLinkRequest::create(['requester_id' => $inviter->id, 'target_id' => $target->id, 'via' => 'invite', 'status' => 'accepted', 'responded_at' => now()]);
        $this->notifications->send($inviter->id, 'link_accepted', "{$target->name} aceptó tu invitación", 'Ya ves su perfil en tu familia.', ['user_id' => $target->id]);
        $this->referrals->creditIfEligible($target, $inviter);

        return $inviter;
    }

    private function pendingFor(User $target, int $requestId): FamilyLinkRequest
    {
        $request = FamilyLinkRequest::with('requester')->where('id', $requestId)->where('target_id', $target->id)->first()
            ?? throw new FamilyLinkException('No encontramos la solicitud.', 404);
        if ($request->status !== 'pending') {
            throw new FamilyLinkException($request->status === 'accepted' ? 'Ya la aceptaste.' : 'Ya la rechazaste.');
        }

        return $request;
    }

    private function assertCanLink(User $owner, User $target, bool $invitation = false): void
    {
        if ((int) $owner->id === (int) $target->id) {
            throw new FamilyLinkException($invitation ? 'Esta invitación la mandaste vos.' : 'Ese es tu propio código.');
        }
        $main = $this->mainProfile($target);
        if (! $main) {
            throw new FamilyLinkException('Esa cuenta todavía no tiene su perfil armado.');
        }
        if (DB::table('profile_user')->where('profile_id', $main->id)->where('user_id', $owner->id)->exists()) {
            throw new FamilyLinkException($invitation ? 'Ya estás en su familia.' : 'Esa persona ya está en tu familia.');
        }
        $count = $owner->visibleProfiles()->count();
        if (! $owner->isPremium() && $count >= 1) {
            throw new FamilyLinkException(
                $invitation ? "{$owner->name} necesita premium para sumar más personas a su familia." : 'Para sumar personas a tu familia necesitás premium.',
                402,
            );
        }
        if ($count >= self::MAX_PROFILES) {
            throw new FamilyLinkException($invitation ? "La familia de {$owner->name} ya está completa." : 'Tu familia ya tiene '.self::MAX_PROFILES.' perfiles.');
        }
    }

    private function mainProfile(User $user): ?Profile
    {
        return Profile::where('owner_id', $user->id)->orderByDesc('is_main')->orderBy('id')->first();
    }

    private function link(User $owner, User $target): void
    {
        DB::table('profile_user')->insertOrIgnore(['profile_id' => $this->mainProfile($target)->id, 'user_id' => $owner->id, 'can_edit' => false]);
    }
}
