<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnmatGlutenFreeProduct;
use App\Support\Rnpa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Consultas al Listado Integrado de alimentos libres de gluten de ANMAT. */
class AnmatController extends Controller
{
    public function glutenFree(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rnpa' => 'nullable|string|max:60',
            'q' => 'nullable|string|min:3|max:100',
        ], [
            'q.min' => 'Escribí al menos 3 letras',
        ]);

        $query = AnmatGlutenFreeProduct::query()->orderByDesc('status')->orderBy('brand');
        if (! empty($data['rnpa'])) {
            $key = Rnpa::key($data['rnpa']);
            if ($key === null) {
                return response()->json(['message' => 'El RNPA no es válido', 'results' => []], 422);
            }
            $query->where('rnpa_key', $key);
        } elseif (! empty($data['q'])) {
            foreach (preg_split('/\s+/', trim($data['q'])) as $word) {
                $like = '%'.addcslashes($word, '%_\\').'%';
                $query->where(fn ($q) => $q->where('brand', 'like', $like)->orWhere('fantasy_name', 'like', $like)->orWhere('denomination', 'like', $like));
            }
        } else {
            return response()->json(['message' => 'Escribí un RNPA o un nombre', 'results' => []], 422);
        }

        return response()->json([
            'results' => $query->limit(30)->get()->map->toPublicArray()->values(),
            'updated_at' => AnmatGlutenFreeProduct::max('seen_at'),
        ]);
    }
}
