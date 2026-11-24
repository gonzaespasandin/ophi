<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\HistoryResult;
use Illuminate\Support\Facades\DB;

/**
 * Lo que una marca verificada ve de sus productos: todo agregado y anónimo.
 * Las restricciones de los hogares se muestran solo si son al menos
 * MIN_HOUSEHOLDS, para que no se pueda reconocer a ninguna familia.
 */
class BrandInsightsService
{
    public const MIN_HOUSEHOLDS = 10;

    /** @return array<string, mixed> */
    public function for(Brand $brand, int $days): array
    {
        $since = now()->subDays($days);
        $productIds = DB::table('products')->where('brand_id', $brand->id)->pluck('id');

        $scans = DB::table('scans_history')->whereIn('product_id', $productIds)->where('scanned_at', '>=', $since);
        $scanCount = (clone $scans)->count();
        $households = (clone $scans)->distinct()->pluck('user_id');

        $results = DB::table('scan_history_results')
            ->join('scans_history', 'scans_history.id', '=', 'scan_history_results.scan_history_id')
            ->whereIn('scans_history.product_id', $productIds)
            ->where('scans_history.scanned_at', '>=', $since)
            ->select('scan_history_results.result', DB::raw('COUNT(*) as total'))
            ->groupBy('scan_history_results.result')
            ->pluck('total', 'result');
        $judged = (int) $results->sum();

        $restrictions = null;
        if ($households->count() >= self::MIN_HOUSEHOLDS) {
            $restrictions = DB::table('ingredient_profile')
                ->join('profiles', 'profiles.id', '=', 'ingredient_profile.profile_id')
                ->join('ingredients', 'ingredients.id', '=', 'ingredient_profile.ingredient_id')
                ->whereIn('profiles.owner_id', $households)
                ->select('ingredients.name', DB::raw('COUNT(DISTINCT profiles.owner_id) as households'))
                ->groupBy('ingredients.id', 'ingredients.name')
                ->orderByDesc('households')
                ->limit(8)
                ->get()
                ->map(fn ($row) => ['name' => $row->name, 'percent' => (int) round($row->households * 100 / $households->count())]);
        }

        return [
            'days' => $days,
            'products' => $productIds->count(),
            'products_with_ingredients' => DB::table('products')->where('brand_id', $brand->id)
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('ingredient_product')->whereColumn('ingredient_product.product_id', 'products.id'))->count(),
            'scans' => $scanCount,
            'households' => $households->count(),
            'unsafe_percent' => $judged > 0 ? (int) round(($results[HistoryResult::RESULT_UNSAFE] ?? 0) * 100 / $judged) : null,
            'restrictions' => $restrictions,
            'favorites' => DB::table('favorites')->whereIn('product_id', $productIds)->count(),
            'open_reports' => DB::table('reports')->whereIn('product_id', $productIds)->where('status', 'published')->count(),
        ];
    }
}
