<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;

/** Los planes con los precios de la web. En las apps manda el precio de la tienda. */
class PlanController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Plan::orderBy('id')->get(['id', 'name', 'price_per_month', 'price_per_year']));
    }
}
