<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GooglePlay\GooglePlayException;
use App\Services\GooglePlay\GooglePlayPurchaseService;
use App\Services\GooglePlay\PurchaseRejectedException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** La app Android confirma acá una compra de Google Play para activar premium. */
class GooglePlaySubscriptionController extends Controller
{
    public function __construct(private readonly GooglePlayPurchaseService $purchases) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => 'required|string|max:100',
            'purchase_token' => 'required|string|max:1000',
        ]);

        try {
            $subscription = $this->purchases->confirm($request->user(), $data['product_id'], $data['purchase_token']);
        } catch (PurchaseRejectedException $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        } catch (GooglePlayException $e) {
            report($e);

            return response()->json(['message' => 'No pudimos verificar la compra con Google Play'], 502);
        }

        return response()->json([
            'message' => 'Premium activado',
            'subscription' => $subscription,
        ]);
    }
}
