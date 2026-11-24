<?php

namespace App\Services;

use App\Support\CustomTerms;

use Illuminate\Support\Collection;

/**
 * Cruza los ingredientes de un producto con la lista de cada perfil. Lo usan la
 * ficha de producto y el resultado provisional de los productos que cargan los
 * usuarios.
 */
class CompatibilityService
{
    /**
     * @param  Collection  $profiles  perfiles con `ingredients` cargados
     * @param  Collection  $ingredients  ingredientes con `parents` cargados
     * @param  callable(mixed): bool  $isTrace  si el ingrediente está como "puede contener"
     * @return array<int, array{result: string, status: string, is_safe: bool, matches: array, trace_matches: array}>
     */
    public function forProfiles(Collection $profiles, Collection $ingredients, callable $isTrace): array
    {
        $compatibility = [];

        foreach ($profiles as $profile) {
            $profileIngredientIds = $profile->ingredients->pluck('id')->toArray();
            // Las restricciones que toleran trazas no cuentan un "puede contener".
            $strictIds = $profile->ingredients
                ->filter(fn ($ingredient) => (int) ($ingredient->pivot?->care ?? 0) === 0)
                ->pluck('id')
                ->toArray();
            $strictAvoidIds = IngredientService::getParentIngredients($strictIds)
                ->merge(IngredientService::getChildrenIngredients($strictIds))
                ->pluck('id')
                ->merge($strictIds)
                ->unique()
                ->values()
                ->toArray();
            $avoidIds = IngredientService::getParentIngredients($profileIngredientIds)
                ->merge(IngredientService::getChildrenIngredients($profileIngredientIds))
                ->pluck('id')
                ->merge($profileIngredientIds)
                ->unique()
                ->values()
                ->toArray();

            $matchingIngredients = $ingredients
                ->filter(function ($ingredient) use ($avoidIds) {
                    $relatedIds = collect([$ingredient->id])
                        ->merge($ingredient->parents->pluck('id'))
                        ->merge($ingredient->parent_ids ?? [])
                        ->map(fn ($id) => (int) $id)
                        ->unique();

                    return $relatedIds->intersect($avoidIds)->isNotEmpty();
                });

            // Lo que el perfil escribió a mano se busca por nombre; cuenta también como traza.
            $terms = $profile->custom_terms ?? [];
            $byTerm = $terms === [] ? collect() : $ingredients
                ->filter(fn ($ingredient) => CustomTerms::match((string) $ingredient->name, $terms) !== null);

            $matches = $matchingIngredients
                ->merge($byTerm)
                ->unique('id')
                ->filter(fn ($ingredient) => ! $isTrace($ingredient))
                ->pluck('name')
                ->values()
                ->toArray();

            $traceMatches = $matchingIngredients
                ->filter(fn ($ingredient) => $isTrace($ingredient))
                ->filter(fn ($ingredient) => collect([$ingredient->id])
                    ->merge($ingredient->parents->pluck('id'))
                    ->merge($ingredient->parent_ids ?? [])
                    ->map(fn ($id) => (int) $id)
                    ->intersect($strictAvoidIds)
                    ->isNotEmpty())
                ->merge($byTerm->filter(fn ($ingredient) => $isTrace($ingredient)))
                ->unique('id')
                ->pluck('name')
                ->values()
                ->toArray();

            $compatibility[$profile->id] = [
                'result' => $matches !== [] ? 'No apto' : ($traceMatches !== [] ? 'Advertencia' : 'Apto'),
                'status' => $matches !== [] ? 'unsafe' : ($traceMatches !== [] ? 'warning' : 'safe'),
                'is_safe' => $matches === [] && $traceMatches === [],
                'matches' => $matches,
                'trace_matches' => $traceMatches,
            ];
        }

        return $compatibility;
    }
}
