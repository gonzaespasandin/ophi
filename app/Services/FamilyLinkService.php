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
    /** Una solicitud se puede reenviar hasta 3 veces, con al menos 24 horas entre envíos. */
    public const MAX_RESENDS = 3;
    public const RESEND_AFTER_HOURS = 24;

    public function __construct(
        private readonly LinkCodeService $codes,
        private readonly NotificationService $notifications,
    ) {}

    /** Con el código de la otra cuenta: le llega la solicitud para aceptar o rechazar. */
    public function request(User $requester, string $code, string $via = 'code'): FamilyLinkRequest
    {
        $target = $this->codes->userFor($code) ?? throw new FamilyLinkException('No encontramos ese código. Revisá que tenga la forma AA 000 AAA.');
        $this->assertCanLink($requester, $target);

        $pending = FamilyLinkRequest::where('requester_id', $requester->id)->where('target_id', $target->id)->where('status', 'pending')->first();
        if ($pending) {
            return $pending;
        }

        $request = FamilyLinkRequest::create(['requester_id' => $requester->id, 'target_id' => $target->id, 'via' => $via, 'last_sent_at' => now()]);
        $this->notifyTarget($request, $requester);

        return $request;
    }

    /** Las solicitudes que mandó la cuenta y siguen esperando respuesta. */
    public function sent(User $requester): \Illuminate\Support\Collection
    {
        return FamilyLinkRequest::with('target:id,name')
            ->where('requester_id', $requester->id)
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->get()
            ->map(fn (FamilyLinkRequest $request) => [
                'id' => $request->id,
                'name' => $request->target?->name,
                'created_at' => $request->created_at?->toIso8601String(),
                'last_sent_at' => ($request->last_sent_at ?? $request->created_at)?->toIso8601String(),
                'resends_left' => max(0, self::MAX_RESENDS - (int) $request->resend_count),
                // null: se puede reenviar ya (o no quedan reenvíos).
                'next_resend_at' => $this->nextResendAt($request)?->toIso8601String(),
            ])
            ->values();
    }

    /** Recordarle la solicitud a la otra cuenta: hasta 3 veces, de a una cada 24 horas. */
    public function resend(User $requester, int $requestId): FamilyLinkRequest
    {
        $request = $this->pendingSentBy($requester, $requestId);
        if ((int) $request->resend_count >= self::MAX_RESENDS) {
            throw new FamilyLinkException('Ya la reenviaste '.self::MAX_RESENDS.' veces.');
        }
        if ($next = $this->nextResendAt($request)) {
            throw new FamilyLinkException('La podés reenviar desde el '.$next->format('d/m').' a las '.$next->format('H:i').'.');
        }
        $request->update(['resend_count' => $request->resend_count + 1, 'last_sent_at' => now()]);
        $this->archiveTargetNotifications($request);
        $this->notifyTarget($request, $requester);

        return $request;
    }

    /** Cancelarla: a la otra cuenta le desaparece de la campana. */
    public function cancel(User $requester, int $requestId): void
    {
        $request = $this->pendingSentBy($requester, $requestId);
        $request->update(['status' => 'cancelled', 'responded_at' => now()]);
        $this->archiveTargetNotifications($request);
    }

    private function pendingSentBy(User $requester, int $requestId): FamilyLinkRequest
    {
        $request = FamilyLinkRequest::where('id', $requestId)->where('requester_id', $requester->id)->first()
            ?? throw new FamilyLinkException('No encontramos la solicitud.', 404);
        if ($request->status !== 'pending') {
            throw new FamilyLinkException('Esa solicitud ya no está pendiente.');
        }

        return $request;
    }

    private function nextResendAt(FamilyLinkRequest $request): ?\Carbon\CarbonInterface
    {
        if ((int) $request->resend_count >= self::MAX_RESENDS) {
            return null;
        }
        $next = ($request->last_sent_at ?? $request->created_at)->copy()->addHours(self::RESEND_AFTER_HOURS);

        return $next->isFuture() ? $next : null;
    }

    private function notifyTarget(FamilyLinkRequest $request, User $requester): void
    {
        $this->notifications->send(
            $request->target_id,
            'link_request',
            "{$requester->name} quiere sumarte a su familia",
            'Si aceptás, va a ver tu perfil para escanear productos pensando en vos. Tu perfil lo seguís editando vos.',
            ['request_id' => $request->id, 'requester_name' => $requester->name],
        );
    }

    /** Los avisos anteriores de esta solicitud dejan de estar en la campana de la otra cuenta. */
    private function archiveTargetNotifications(FamilyLinkRequest $request): void
    {
        $ids = \App\Models\Notification::where('kind', 'link_request')->where('data->request_id', $request->id)->pluck('id');
        DB::table('user_notification')->where('user_id', $request->target_id)->whereIn('notification_id', $ids)->update(['is_archived' => true, 'is_read' => true]);
    }

    public function accept(User $target, int $requestId): FamilyLinkRequest
    {
        $request = $this->pendingFor($target, $requestId);
        $requester = $request->requester;
        $this->assertCanLink($requester, $target);
        $this->link($requester, $target);
        $request->update(['status' => 'accepted', 'responded_at' => now()]);
        $this->notifications->send($requester->id, 'link_accepted', "{$target->name} aceptó sumarse a tu familia", 'Ya ves su perfil en tu familia.', ['user_id' => $target->id]);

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
        return $this->codes->userFor($code);
    }

    /** Aceptar la invitación de otra cuenta: esa cuenta pasa a ver el perfil de quien acepta. */
    public function acceptInvitation(User $target, string $code): User
    {
        $inviter = $this->inviter($code) ?? throw new FamilyLinkException('La invitación no es válida.');
        $this->assertCanLink($inviter, $target, invitation: true);
        $this->link($inviter, $target);
        FamilyLinkRequest::create(['requester_id' => $inviter->id, 'target_id' => $target->id, 'via' => 'invite', 'status' => 'accepted', 'responded_at' => now()]);
        $this->notifications->send($inviter->id, 'link_accepted', "{$target->name} aceptó tu invitación", 'Ya ves su perfil en tu familia.', ['user_id' => $target->id]);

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
        $profileId = $this->mainProfile($target)->id;
        DB::table('profile_user')->insertOrIgnore(['profile_id' => $profileId, 'user_id' => $owner->id, 'can_edit' => false]);
        // Entra a Personas y al Hogar (después se puede mover a otros grupos).
        app(GroupService::class)->addToHome($owner, $profileId);
    }
}
