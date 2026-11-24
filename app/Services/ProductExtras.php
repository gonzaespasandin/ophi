<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Anmat\AnmatProductInfo;
use Illuminate\Support\Facades\Auth;

/** Lo que la ficha agrega al producto: datos de ANMAT y si está en favoritos. */
class ProductExtras
{
    public function __construct(private AnmatProductInfo $anmat, private FavoriteService $favorites) {}

    public function annotate(?Product $product): ?Product
    {
        if (! $product) {
            return null;
        }
        $this->anmat->annotate($product);
        $product->setAttribute('is_favorite', $this->favorites->isFavorite(Auth::user(), $product));
        $product->setAttribute('in_shopping_list', Auth::check() && app(ShoppingListService::class)->contains(Auth::user(), $product->id));

        return $product;
    }
}
