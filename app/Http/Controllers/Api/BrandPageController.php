<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

/** La página de una marca: lo que declara (si está verificada) y sus productos. */
class BrandPageController extends Controller
{
    private const MAX_PRODUCTS = 60;

    public function show(int $id): JsonResponse
    {
        $brand = Brand::findOrFail($id);
        $public = ['id' => $brand->id, 'name' => $brand->name, 'verified' => $brand->verified, 'sponsored' => $brand->sponsored];
        if ($brand->verified) {
            $public += [
                'verified_at' => $brand->verified_at?->toIso8601String(),
                'description' => $brand->description,
                'website' => $brand->website,
                'allergen_policy' => $brand->allergen_policy,
            ];
        }

        $products = Product::with(['ingredients.parents', 'brand'])
            ->select('id', 'name', 'img', 'img_alt', 'brand_id', 'category_id', 'barcode')
            ->where('brand_id', $brand->id)
            ->where(fn ($active) => $active->whereNull('active')->orWhere('active', true))
            ->orderByRaw('(select count(*) from scans_history where scans_history.product_id = products.id and scans_history.scanned_at >= ?) desc', [now()->subDays(90)])
            ->orderBy('name')
            ->limit(self::MAX_PRODUCTS)
            ->get();

        return response()->json(['brand' => $public, 'products' => $products, 'total' => Product::where('brand_id', $brand->id)->count()]);
    }
}
