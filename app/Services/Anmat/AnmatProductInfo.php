<?php

namespace App\Services\Anmat;

use App\Models\AnmatGlutenFreeProduct;
use App\Models\AnmatRecall;
use App\Models\Product;
use App\Support\Rnpa;

/**
 * Lo que ANMAT dice de un producto, por su RNPA: si figura en el Listado
 * Integrado de alimentos libres de gluten y si tiene un retiro en curso.
 */
class AnmatProductInfo
{
    public function annotate(?Product $product): ?Product
    {
        if (! $product) {
            return null;
        }
        $key = Rnpa::key($product->rnpa);
        $glutenFree = $key ? AnmatGlutenFreeProduct::where('rnpa_key', $key)->where('status', 'VIGENTE')->first() : null;
        $recalls = $key
            ? AnmatRecall::whereIn('id', fn ($query) => $query->select('anmat_recall_id')->from('anmat_recall_rnpas')->where('rnpa_key', $key))
                ->latest('id')->get()->filter->isActive()->values()
            : collect();

        $product->setAttribute('anmat_gluten_free', $glutenFree?->toPublicArray());
        $product->setAttribute('anmat_recalls', $recalls->map->toPublicArray()->all());

        return $product;
    }
}
