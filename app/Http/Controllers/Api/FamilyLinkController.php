<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FamilyLinkException;
use App\Services\FamilyLinkService;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Vincular cuentas: el código propio, las solicitudes y las invitaciones. */
class FamilyLinkController extends Controller
{
    public function __construct(private readonly FamilyLinkService $links, private readonly ReferralService $referrals) {}

    public function code(Request $request): JsonResponse
    {
        $code = $this->referrals->codeFor($request->user());

        return response()->json([
            'code' => ReferralService::display($code),
            'invite_url' => url('/vincular/'.$code),
        ]);
    }

    public function request(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20', 'via' => 'nullable|in:code,qr'], ['code.required' => 'Escribí el código de la otra persona']);

        return $this->attempt(function () use ($request, $data) {
            $link = $this->links->request($request->user(), $data['code'], $data['via'] ?? 'code');

            return ['message' => "Le mandamos la solicitud a {$link->target->name}. Cuando acepte, vas a ver su perfil en tu familia."];
        });
    }

    public function sent(Request $request): JsonResponse
    {
        return response()->json($this->links->sent($request->user()));
    }

    public function resend(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $link = $this->links->resend($request->user(), $id);

            return ['message' => "Le recordamos la solicitud a {$link->target->name}."];
        });
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->links->cancel($request->user(), $id);

            return ['message' => 'Eliminaste la solicitud.'];
        });
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $link = $this->links->accept($request->user(), $id);

            return ['message' => "Listo: {$link->requester->name} ya ve tu perfil."];
        });
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->attempt(function () use ($request, $id) {
            $this->links->reject($request->user(), $id);

            return ['message' => 'Rechazaste la solicitud.'];
        });
    }

    public function invitation(string $code): JsonResponse
    {
        $inviter = $this->links->inviter($code);
        abort_unless($inviter, 404, 'La invitación no es válida');

        return response()->json(['name' => $inviter->name, 'code' => ReferralService::display($inviter->referral_code)]);
    }

    public function acceptInvitation(Request $request, string $code): JsonResponse
    {
        return $this->attempt(function () use ($request, $code) {
            $inviter = $this->links->acceptInvitation($request->user(), $code);

            return ['message' => "Listo: {$inviter->name} ya ve tu perfil."];
        });
    }

    private function attempt(callable $action): JsonResponse
    {
        try {
            return response()->json($action());
        } catch (FamilyLinkException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['code' => [$e->getMessage()]], 'premium_required' => $e->status === 402], $e->status);
        }
    }
}
