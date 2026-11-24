<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** El código de invitación propio y canjear el de otra cuenta. */
class ReferralController extends Controller
{
    public function __construct(private readonly ReferralService $referrals) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->referrals->summary($request->user()));
    }

    public function redeem(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:20'], ['code.required' => 'Escribí el código de invitación']);

        try {
            $this->referrals->redeem($request->user(), $data['code']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['code' => [$e->getMessage()]]], 422);
        }

        return response()->json([
            'message' => 'Listo: tenés '.ReferralService::REWARD_DAYS.' días de premium de regalo',
            'summary' => $this->referrals->summary($request->user()->fresh()),
        ]);
    }
}
