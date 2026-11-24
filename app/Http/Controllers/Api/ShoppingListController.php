<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShoppingListItem;
use App\Services\ShoppingListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** La lista de compras compartida con la familia. */
class ShoppingListController extends Controller
{
    public function __construct(private readonly ShoppingListService $lists) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->lists->listsFor($request->user()));
    }

    public function store(Request $request, int $ownerId): JsonResponse
    {
        abort_unless($this->lists->canAccess($request->user(), $ownerId), 404);
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id|required_without:text',
            'text' => 'nullable|string|min:2|max:80|required_without:product_id',
        ], [
            'text.required_without' => 'Escribí qué querés sumar a la lista',
            'text.min' => 'Escribí al menos 2 letras',
            'text.max' => 'Hasta 80 letras',
        ]);

        $item = $this->lists->add($request->user(), $ownerId, $data['product_id'] ?? null, $data['text'] ?? null);

        return response()->json($this->lists->payload($item, $request->user()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = $this->item($request, $id);
        $data = $request->validate(['checked' => 'required|boolean']);
        $item->update(['checked' => $data['checked']]);

        return response()->json($this->lists->payload($item, $request->user()));
    }

    public function destroy(Request $request, int $id): Response
    {
        $this->item($request, $id)->delete();

        return response()->noContent();
    }

    /** Borra lo ya tachado. */
    public function clearChecked(Request $request, int $ownerId): Response
    {
        abort_unless($this->lists->canAccess($request->user(), $ownerId), 404);
        ShoppingListItem::where('owner_id', $ownerId)->where('checked', true)->delete();

        return response()->noContent();
    }

    private function item(Request $request, int $id): ShoppingListItem
    {
        $item = ShoppingListItem::findOrFail($id);
        abort_unless($this->lists->canAccess($request->user(), (int) $item->owner_id), 404);

        return $item;
    }
}
