<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Las categorías para explorar productos aptos. Solo las oficiales (las de
 * ANMAT, en mayúsculas: las importadas de Open Food Facts son ramas largas y
 * repetidas), sin las de uso industrial y con productos suficientes.
 */
class CategoryBrowseService
{
    private const CACHE_KEY = 'browsable_categories_v1';
    public const MIN_PRODUCTS = 20;
    private const INDUSTRIAL = '/ADITIV|MATERIAS PRIMAS|FERMENTO|COADYUVANTE|ENZIMA|INDUSTRIA|RECUBRIMIENTOS|RELLENOS DE/u';

    /** @return Collection<int, array{id: int, name: string, products: int}> */
    public function browsable(): Collection
    {
        return Cache::remember(self::CACHE_KEY, now()->addHours(6), fn () => $this->build());
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** "CONFITURAS ( COMPOTAS; DULCES )" → "Confituras". */
    public static function displayName(string $name): string
    {
        $plain = trim(preg_replace('/\s*\(.*$/u', '', $name) ?? $name);

        return Str::ucfirst(mb_strtolower($plain === '' ? $name : $plain));
    }

    private function build(): Collection
    {
        return DB::table('categories')
            ->join('products', 'products.category_id', '=', 'categories.id')
            ->where(fn ($active) => $active->whereNull('products.active')->orWhere('products.active', true))
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('ingredient_product')->whereColumn('ingredient_product.product_id', 'products.id'))
            ->groupBy('categories.id', 'categories.name')
            ->havingRaw('COUNT(*) >= ?', [self::MIN_PRODUCTS])
            ->get(['categories.id', 'categories.name', DB::raw('COUNT(*) as products')])
            ->filter(fn ($category) => trim($category->name) !== ''
                && $category->name === mb_strtoupper($category->name)
                && ! preg_match(self::INDUSTRIAL, $category->name))
            ->map(fn ($category) => [
                'id' => (int) $category->id,
                'name' => self::displayName($category->name),
                'products' => (int) $category->products,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }
}
