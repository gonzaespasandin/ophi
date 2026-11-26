<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShoppingListItem;
use App\Services\ShoppingListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Las listas de compras: las propias (varias, con nombre) y las de las personas del Hogar. */
class ShoppingListController extends Controller
{
    public function __construct(private readonly ShoppingListService $lists) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->lists->listsFor($request->user()));
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:40'], ['name.required' => 'Ponele un nombre a la lista']);
        $list = $this->lists->create($request->user(), $data['name']);

        return response()->json($this->lists->listPayload($list, $request->user()), 201);
    }

    public function rename(Request $request, int $id): JsonResponse
    {
        $list = $this->lists->ownList($request->user(), $id);
        $data = $request->validate(['name' => 'required|string|max:40'], ['name.required' => 'Ponele un nombre a la lista']);
        $list->update(['name' => trim($data['name'])]);

        return response()->json($this->lists->listPayload($list, $request->user()));
    }

    /** Solo quien la creó la borra, con todo lo que tiene. */
    public function delete(Request $request, int $id): Response
    {
        $this->lists->ownList($request->user(), $id)->delete();

        return response()->noContent();
    }

    /** Destilda todo para volver a usarla. */
    public function reset(Request $request, int $id): JsonResponse
    {
        $list = $this->lists->visibleList($request->user(), $id);
        $this->lists->reset($list);

        return response()->json($this->lists->listPayload($list, $request->user()));
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $list = $this->lists->visibleList($request->user(), $id);
        // La lista se arma con productos de la base: así cada uno muestra si es apto para la familia.
        $data = $request->validate(['product_id' => 'required|integer|exists:products,id'], ['product_id.required' => 'Elegí un producto']);

        $item = $this->lists->add($request->user(), $list, $data['product_id']);

        return response()->json($this->lists->payload($item, $request->user()), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = $this->item($request, $id);
        $data = $request->validate(['checked' => 'required|boolean']);
        $item->update(['checked' => $data['checked']]);
        $item->list?->touch();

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

    /** Borra lo ya tachado de una lista. */
    public function clearChecked(Request $request, int $id): Response
    {
        $this->lists->visibleList($request->user(), $id)->items()->where('checked', true)->delete();

        return response()->noContent();
    }

    private function item(Request $request, int $id): ShoppingListItem
    {
        $item = ShoppingListItem::findOrFail($id);
        abort_unless($this->lists->canAccess($request->user(), (int) $item->owner_id), 404);

        return $item;
    }
}
