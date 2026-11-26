<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HouseholdPlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plan hogar: los 3 lugares de premium para personas del Hogar. */
class HouseholdPlanController extends Controller
{
    public function __construct(private readonly HouseholdPlanService $household) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->household->summary($request->user()));
    }

    public function seats(Request $request): JsonResponse
    {
        $data = $request->validate(['user_ids' => 'present|array|max:'.HouseholdPlanService::SEATS, 'user_ids.*' => 'integer']);
        $this->household->setSeats($request->user(), $data['user_ids']);

        return response()->json($this->household->summary($request->user()));
    }
}
