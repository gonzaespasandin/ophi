<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/** "Reportar un error" en la ficha de producto. */
class ProductReportController extends Controller
{
    public function store(int $id, Request $request): JsonResponse
    {
        $product = Product::findOrFail($id);

        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(Report::REASONS))],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Elegí qué está mal',
            'reason.in' => 'Elegí qué está mal',
            'comment.max' => 'El comentario no puede superar los 1000 caracteres',
        ]);

        // Tocar dos veces "Enviar" no duplica el reporte.
        $alreadySent = Report::where('user_id', Auth::id())
            ->where('product_id', $product->id)
            ->where('reason', $data['reason'])
            ->where('status', 'published')
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if (! $alreadySent) {
            Report::create([
                'user_id' => Auth::id(),
                'product_id' => $product->id,
                'reason' => $data['reason'],
                'title' => mb_substr(Report::REASONS[$data['reason']].' · '.$product->name, 0, 255),
                'body' => trim($data['comment'] ?? '') !== '' ? trim($data['comment']) : '(sin comentario)',
                'status' => 'published',
            ]);
        }

        return response()->json(['message' => '¡Gracias! Vamos a revisar el producto'], $alreadySent ? 200 : 201);
    }
}
