<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Product;
use App\Services\LookShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** "Mirá esto" y "Estoy en el súper". */
class LookShareController extends Controller
{
    public function __construct(private readonly LookShareService $looks) {}

    public function share(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'recipient_ids' => 'required|array|min:1|max:10',
            'recipient_ids.*' => 'integer',
            'price' => 'nullable|numeric|min:0|max:100000000',
            'phrase' => 'nullable|in:'.implode(',', array_keys(LookShareService::PHRASES)),
        ], ['recipient_ids.required' => 'Elegí al menos una persona.']);
        $count = $this->looks->share($request->user(), Product::with('brand')->findOrFail($data['product_id']), $data['recipient_ids'], isset($data['price']) ? (float) $data['price'] : null, $data['phrase'] ?? null);

        return response()->json(['sent' => $count]);
    }

    public function react(Request $request, Notification $notification): JsonResponse
    {
        $data = $request->validate(['reaction' => 'required|in:'.implode(',', array_keys(LookShareService::REACTIONS))]);
        $this->looks->react($request->user(), $notification, $data['reaction']);

        return response()->json(['reaction' => $data['reaction']]);
    }

    public function atStore(Request $request): JsonResponse
    {
        return response()->json(['sent' => $this->looks->atStore($request->user())]);
    }
}
