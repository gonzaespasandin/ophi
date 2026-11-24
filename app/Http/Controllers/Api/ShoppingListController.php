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
        // La lista se arma con productos de la base: así cada uno muestra si es apto para la familia.
        $data = $request->validate(['product_id' => 'required|integer|exists:products,id'], ['product_id.required' => 'Elegí un producto']);

        $item = $this->lists->add($request->user(), $ownerId, $data['product_id'], null);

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

    /** Saca el producto de las listas que ve la cuenta. */
    public function removeProduct(Request $request, int $productId): Response
    {
        $this->lists->removeProduct($request->user(), $productId);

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
