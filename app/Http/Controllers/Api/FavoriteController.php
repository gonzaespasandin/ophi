<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\FavoriteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class FavoriteController extends Controller
{
    public function __construct(private FavoriteService $favorites) {}

    public function index(): JsonResponse
    {
        return response()->json($this->favorites->products(Auth::user()));
    }

    public function store(int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $this->favorites->add(Auth::user(), $product);

        return response()->json(['message' => 'Guardado en favoritos', 'is_favorite' => true]);
    }

    public function destroy(int $productId): JsonResponse
    {
        $this->favorites->remove(Auth::user(), $productId);

        return response()->json(['message' => 'Quitado de favoritos', 'is_favorite' => false]);
    }
}
