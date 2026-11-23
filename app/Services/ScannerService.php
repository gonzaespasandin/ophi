<?php

namespace App\Services;

use App\Models\Product;
use App\Services\Anmat\AnmatProductInfo;

class ScannerService
{
    /**
     * Busca un barcode en la DB principal de Ophi.
     */
    public function process_code(string $barcode)
    {
        $product = Product::with(['ingredients.parents', 'brand', 'category', 'categories'])
            ->where('barcode', $barcode)
            ->first();

        return app(AnmatProductInfo::class)->annotate($product);
    }
}
