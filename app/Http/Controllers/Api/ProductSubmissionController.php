<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSubmission;
use App\Services\ProductSubmissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/** Un usuario carga con fotos un producto que ophi no tiene. */
class ProductSubmissionController extends Controller
{
    public function __construct(private ProductSubmissionService $submissions) {}

    public function store(Request $request): JsonResponse
    {
        $photo = 'file|image|mimes:jpeg,jpg,png,webp|max:8192';
        $data = $request->validate([
            'barcode' => 'required|digits_between:8,14',
            'name' => 'required|string|min:2|max:255',
            'brand' => 'required|string|min:1|max:255',
            'ingredients_image' => "required|$photo",
            'front_image' => "nullable|$photo",
        ], [
            'barcode.*' => 'El código no es válido',
            'name.required' => 'Escribí el nombre del producto',
            'name.min' => 'Escribí el nombre del producto',
            'brand.required' => 'Escribí la marca',
            'ingredients_image.required' => 'Falta la foto de los ingredientes',
            'ingredients_image.*' => 'La foto de los ingredientes no es válida',
            'front_image.*' => 'La foto del frente no es válida',
        ]);

        if (Product::where('barcode', $data['barcode'])->exists()) {
            return response()->json(['message' => 'Este producto ya está en ophi'], 409);
        }

        $pending = ProductSubmission::where('user_id', Auth::id())
            ->where('barcode', $data['barcode'])
            ->where('status', 'pending')
            ->exists();
        if ($pending) {
            return response()->json(['message' => 'Ya cargaste este producto: lo estamos revisando'], 409);
        }

        try {
            $submission = $this->submissions->submit(
                Auth::user(),
                $data,
                $request->file('ingredients_image'),
                $request->file('front_image'),
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => 'No pudimos leer una de las fotos'], 422);
        }

        return response()->json($this->submissions->analysis($submission, Auth::user()), 201);
    }
}
