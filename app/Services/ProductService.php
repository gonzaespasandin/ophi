<?php

namespace App\Services;

use App\Models\Product;
use App\Support\CustomTerms;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;

class ProductService
{
    /**
     * How many products to pull before judging them profile by profile. The
     * database can only rule out what everybody avoids, so the final filter
     * happens in PHP and needs room to still reach the requested limit.
     */
    private const CANDIDATE_MULTIPLIER = 4;

    /**
     * Products no profile of the household has to avoid, each annotated with the
     * profiles it is safe for so the home can say who it is recommended to.
     *
     * A product is worth suggesting when at least one profile can eat it: the
     * ones everybody can eat come first.
     */
    static public function getProductsSafeForAnyProfile(int $limit = 7): \Illuminate\Support\Collection
    {
        if(!Auth::check()) {
            return collect();
        }

        $avoidedByProfile = UserService::getAvoidedIngredientIdsByProfile();

        if($avoidedByProfile->isEmpty()) {
            return collect();
        }

        $termsByProfile = UserService::getCustomTermsByProfile();
        $avoidedByEveryProfile = self::ingredientsNobodyCanEat($avoidedByProfile);

        return Product::with(['ingredients:id,name', 'brand'])
            ->select('id', 'name', 'img', 'img_alt', 'brand_id', 'category_id')
            // Sin ingredientes cargados no hay con qué decir que es apto.
            ->whereHas('ingredients')
            ->whereDoesntHave('ingredients', function($query) use ($avoidedByEveryProfile) {
                $query->whereIn('ingredients.id', $avoidedByEveryProfile);
            })
            ->limit($limit * self::CANDIDATE_MULTIPLIER)
            ->get()
            ->map(fn (Product $product) => self::withSafeProfiles($product, $avoidedByProfile, $termsByProfile))
            ->filter(fn (Product $product) => count($product->safe_for_profile_ids) > 0)
            ->sortByDesc(fn (Product $product) => count($product->safe_for_profile_ids))
            ->take($limit)
            ->values();
    }

    /**
     * The ingredients every single profile avoids. Nothing containing one of
     * these can be recommended to anybody, so the database can drop them upfront.
     *
     * @param  \Illuminate\Support\Collection<int, array<int, int>>  $avoidedByProfile
     * @return array<int, int>
     */
    static private function ingredientsNobodyCanEat(\Illuminate\Support\Collection $avoidedByProfile): array
    {
        $shared = $avoidedByProfile->reduce(
            fn (?array $carry, array $avoided) => $carry === null
                ? $avoided
                : array_intersect($carry, $avoided)
        );

        return array_values($shared ?? []);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<int, int>>  $avoidedByProfile
     * @param  \Illuminate\Support\Collection<int, array<int, string>>  $termsByProfile
     */
    static private function withSafeProfiles(Product $product, \Illuminate\Support\Collection $avoidedByProfile, \Illuminate\Support\Collection $termsByProfile): Product
    {
        $ingredientIds = $product->ingredients->pluck('id')->all();
        $names = $product->ingredients->pluck('name')->all();

        $product->safe_for_profile_ids = $avoidedByProfile
            ->filter(fn (array $avoided) => count(array_intersect($ingredientIds, $avoided)) === 0)
            ->filter(function (array $avoided, int $profileId) use ($names, $termsByProfile) {
                $terms = $termsByProfile[$profileId] ?? [];

                return $terms === [] || collect($names)->every(fn ($name) => CustomTerms::match((string) $name, $terms) === null);
            })
            ->keys()
            ->all();

        // The home only needs to name the product, not to re-check it.
        $product->unsetRelation('ingredients');

        return $product;
    }

    /**
     * Productos aptos para todo el hogar: ningún ingrediente (ni traza) que
     * evite algún perfil, ni nada que coincida con lo que escribieron a mano, y
     * con los ingredientes cargados. Primero los más escaneados.
     */
    static public function safeProductsQuery(int $brand_id = 0, int $category_id = 0, int $avoidProduct = 0): ?\Illuminate\Database\Eloquent\Builder
    {
        if(!Auth::check()) {
            return null;
        }

        $avoidIngredients = UserService::getAvoidedIngredients(returnOnlyIds: true);
        $terms = UserService::getCustomTerms();

        $query = Product::with(['ingredients.parents', 'brand', 'category', 'categories'])
            ->select('id', 'name', 'img', 'img_alt', 'brand_id', 'category_id')
            ->where('id', '!=', $avoidProduct)
            ->where(fn ($active) => $active->whereNull('active')->orWhere('active', true))
            ->whereHas('ingredients');

        if ($brand_id !== 0) {
            $query->where('brand_id', $brand_id);
        }

        if ($category_id !== 0) {
            $query->where(function ($categoryQuery) use ($category_id) {
                $categoryQuery->where('category_id', $category_id)
                    ->orWhereHas('categories', function ($pivotQuery) use ($category_id) {
                        $pivotQuery->where('categories.id', $category_id);
                    });
            });
        }

        $query->whereDoesntHave('ingredients', function($q) use ($avoidIngredients) {
            $q->whereIn('id', $avoidIngredients);
        });

        if ($terms !== []) {
            // La base compara sin tildes ni mayúsculas, igual que CustomTerms.
            $query->whereDoesntHave('ingredients', function ($q) use ($terms) {
                $q->where(function ($names) use ($terms) {
                    foreach ($terms as $term) {
                        $names->orWhere('ingredients.name', 'like', '%'.addcslashes($term, '%_\\').'%');
                    }
                });
            });
        }

        return $query
            ->orderByRaw('(select count(*) from scans_history where scans_history.product_id = products.id and scans_history.scanned_at >= ?) desc', [now()->subDays(90)])
            ->orderBy('id');
    }

    static public function getSafeProducts(int $brand_id = 0, int $category_id = 0, int $limit = 7, int $avoidProduct = 0): array | \Illuminate\Database\Eloquent\Collection
    {
        $query = self::safeProductsQuery($brand_id, $category_id, $avoidProduct);
        if (! $query) {
            return [];
        }

        $products = $query->limit($limit)->get();

        return $category_id !== 0 ? self::withSponsored($products, $category_id, $avoidProduct, $limit) : $products;
    }

    /**
     * Como mucho un producto patrocinado, primero. Sale de la misma consulta de
     * aptos: nunca se le muestra a un perfil para el que no sirve.
     */
    static public function withSponsored(\Illuminate\Database\Eloquent\Collection $products, int $category_id, int $avoidProduct, int $limit): \Illuminate\Database\Eloquent\Collection
    {
        $sponsored = self::safeProductsQuery(category_id: $category_id, avoidProduct: $avoidProduct)
            ?->whereHas('brand', fn ($brand) => $brand->sponsoring())
            ->first();
        if (! $sponsored) {
            return $products;
        }
        // Solo este lleva la etiqueta: los demás de la misma marca aparecen por su cuenta.
        $sponsored->setAttribute('sponsored', true);

        return $products->reject(fn ($product) => $product->id === $sponsored->id)
            ->prepend($sponsored)
            ->take($limit)
            ->values();
    }

    /**
     * Search products by queries
     */
    static public function search(Request $request) 
    {   
        $queries = $request->query();
        unset($queries['page']);

        $query = Product::with(['ingredients.parents', 'brand', 'category', 'categories']);

        if ($request->query('q')) {
            self::matchText($query, trim($request->query('q')));
        }

        if($request->query('brands')) {
            $brands = explode(',', $queries['brands']);
            $query->whereIn('brand_id', $brands);
        }

        $products = $query->paginate(7);

        return $products;
    }

    /**
     * Look for a specific product
     */
    static public function findByNameAndBrand(string $name, string $brand) 
    {
        $product = Product::with(['ingredients.parents', 'brand'])
            ->where('name', $name)
            ->whereHas('brand', function($query) use ($brand) {
                $query->where('name', $brand);
            })
        ->get();

        app(ProductExtras::class)->annotate($product->first());

        $safeProducts = ProductService::getSafeProducts(
            category_id: $product[0]->category_id,
            avoidProduct: $product[0]->id
        );
        $product['safeProducts'] = $safeProducts;

        return $product;
    }

    static public function findMatchByName(string $name) {
        $query = Product::with(['brand', 'ingredients.parents'])->select('id', 'name', 'barcode', 'brand_id');
        self::matchText($query, trim($name));

        return $query->limit(4)->get();
    }

    /**
     * Lo que se escribió en el buscador. Solo números: el código de barras o el
     * RNPA (por el principio, con índice). Con letras: nombre o marca, sin
     * mirar esas columnas. La marca se busca una sola vez y no producto por
     * producto.
     */
    static public function matchText(\Illuminate\Database\Eloquent\Builder $query, string $text): void
    {
        if ($text === '') {
            return;
        }
        if (! preg_match('/[\p{L}]/u', $text) && strlen($digits = preg_replace('/\D/', '', $text)) >= 4) {
            // El RNPA puede estar guardado con o sin el cero adelante.
            $rnpa = ltrim($digits, '0');
            $query->where(fn ($codes) => $codes->where('barcode', 'like', $digits.'%')
                ->orWhere('rnpa', 'like', $digits.'%')
                ->when($rnpa !== '' && $rnpa !== $digits, fn ($withoutZero) => $withoutZero->orWhere('rnpa', 'like', $rnpa.'%'))
                ->when($rnpa === $digits, fn ($withZero) => $withZero->orWhere('rnpa', 'like', '0'.$digits.'%')));

            return;
        }
        $like = '%'.addcslashes($text, '%_\\').'%';
        $query->where(fn ($names) => $names->where('name', 'like', $like)
            ->orWhereIn('brand_id', fn ($brands) => $brands->select('id')->from('brands')->where('name', 'like', $like)));
    }

    static public function getOrigins(?string $query = null) {
        $origins = Product::query()
            ->select('origin as name')
            ->whereNotNull('origin')
            ->where('origin', '!=', '');

        if ($query !== null && trim($query) !== '') {
            $origins->where('origin', 'like', '%' . trim($query) . '%');
        }

        return $origins
            ->distinct()
            ->orderBy('origin')
            ->limit(80)
            ->get();
    }
}
