<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lo que las apps guardan para escanear sin conexión, además de los productos
 * que cada usuario ya escaneó: los más escaneados de los últimos días, con sus
 * ingredientes en un formato compacto (cada ingrediente una sola vez). Con
 * esto la app calcula el resultado sin internet.
 */
class OfflineCatalogService
{
    private const CACHE_KEY = 'offline_catalog_v2';

    /** Cuántos productos van y de qué ventana de escaneos salen. */
    public const TOP = 30;
    public const DAYS = 90;

    public function snapshot(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addHours(6), fn () => $this->build());
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function build(): array
    {
        $top = DB::table('scans_history')
            ->join('products', 'products.id', '=', 'scans_history.product_id')
            ->where('scans_history.scanned_at', '>=', now()->subDays(self::DAYS))
            ->whereNotNull('products.barcode')
            ->where('products.barcode', '!=', '')
            ->where(fn ($query) => $query->whereNull('products.active')->orWhere('products.active', true))
            ->groupBy('scans_history.product_id')
            ->orderByRaw('COUNT(*) DESC')
            ->orderByRaw('MAX(scans_history.scanned_at) DESC')
            ->limit(self::TOP)
            ->pluck('scans_history.product_id');

        $order = $top->flip();
        $products = DB::table('products')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->whereIn('products.id', $top)
            ->get(['products.id', 'products.barcode', 'products.name', 'brands.name as brand'])
            ->sortBy(fn ($product) => $order[$product->id])
            ->values();

        $links = DB::table('ingredient_product')
            ->whereIn('product_id', $products->pluck('id'))
            ->orderBy('product_id')
            ->get(['product_id', 'ingredient_id', 'is_trace'])
            ->groupBy('product_id');

        $ingredientIds = $links->flatten(1)->pluck('ingredient_id')->unique()->values();
        $parents = DB::table('ingredient_ingredient')
            ->whereIn('child_id', $ingredientIds)
            ->get(['child_id', 'parent_id'])
            ->groupBy('child_id');
        $names = DB::table('ingredients')->whereIn('id', $ingredientIds)->pluck('name', 'id');

        $ingredients = [];
        foreach ($names as $id => $name) {
            $ingredients[(string) $id] = [$name, ($parents[$id] ?? collect())->pluck('parent_id')->map(fn ($p) => (int) $p)->values()->all()];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'ingredients' => (object) $ingredients,
            // [id, código, nombre, marca, [[ingrediente, traza 0/1], ...]]
            'products' => $products->map(fn ($product) => [
                (int) $product->id,
                (string) $product->barcode,
                (string) $product->name,
                (string) ($product->brand ?? ''),
                ($links[$product->id] ?? collect())->map(fn ($link) => [(int) $link->ingredient_id, (int) (bool) $link->is_trace])->values()->all(),
            ])->values()->all(),
        ];
    }
}
