<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** El código de referidos propio y, antes de registrarse, de quién es un código. */
class ReferralController extends Controller
{
    public function __construct(private readonly ReferralService $referrals) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->referrals->summary($request->user()));
    }

    /** Sin sesión, al crear la cuenta: quién invita y si el código todavía sirve. */
    public function lookup(string $code): JsonResponse
    {
        $referrer = $this->referrals->referrerFor($code);
        if (! $referrer) {
            return response()->json(['message' => 'No encontramos ese código de invitación.'], 404);
        }
        if ($this->referrals->remaining($referrer) <= 0) {
            return response()->json(['message' => 'Ese código ya alcanzó su límite de invitaciones.'], 422);
        }

        return response()->json([
            'name' => $referrer->name,
            'code' => ReferralService::display($referrer->referral_code),
            'reward_days' => ReferralService::REWARD_DAYS,
        ]);
    }
}
