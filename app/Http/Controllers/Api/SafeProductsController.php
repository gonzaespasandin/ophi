<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Services\CategoryBrowseService;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Productos aptos para todo el hogar: las alternativas de un producto (su
 * misma categoría) y el recorrido por categorías.
 */
class SafeProductsController extends Controller
{
    private const PER_PAGE = 20;

    /** Alternativas aptas de la misma categoría que el producto. */
    public function alternatives(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $category = $product->category_id ? Category::find($product->category_id) : null;
        $products = $category ? ProductService::getSafeProducts(category_id: $category->id, limit: 10, avoidProduct: $product->id) : [];

        return response()->json([
            'category' => $category ? ['id' => $category->id, 'name' => CategoryBrowseService::displayName($category->name)] : null,
            'products' => $products,
        ]);
    }

    public function categories(CategoryBrowseService $browse): JsonResponse
    {
        return response()->json($browse->browsable());
    }

    /** Una página de productos aptos de la categoría. */
    public function inCategory(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);
        $page = max(1, (int) $request->query('page', 1));
        $query = ProductService::safeProductsQuery(category_id: $category->id);
        $products = $query ? $query->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE + 1)->get() : collect();
        if ($page === 1 && $products->isNotEmpty()) {
            // El patrocinado va primero en la primera página; si además le toca un lugar más adelante, ahí también aparece.
            $products = ProductService::withSponsored($products, $category->id, 0, self::PER_PAGE + 1);
        }

        return response()->json([
            'category' => ['id' => $category->id, 'name' => CategoryBrowseService::displayName($category->name)],
            'products' => $products->take(self::PER_PAGE)->values(),
            'next_page' => $products->count() > self::PER_PAGE ? $page + 1 : null,
        ]);
    }
}
