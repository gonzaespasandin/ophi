<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductSubmission;
use App\Services\ProductSubmissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Las cargas de productos que hacen los usuarios desde las apps. */
class SubmissionController extends Controller
{
    public function __construct(private ProductSubmissionService $submissions) {}

    public function index(Request $request)
    {
        $status = in_array($request->query('estado'), ['pending', 'approved', 'rejected'], true) ? $request->query('estado') : 'pending';

        return view('submissions.index', [
            'status' => $status,
            'submissions' => ProductSubmission::with('user')->where('status', $status)->latest()->paginate(20)->withQueryString(),
            'pendingCount' => ProductSubmission::where('status', 'pending')->count(),
        ]);
    }

    public function show(int $id)
    {
        $submission = ProductSubmission::with(['user', 'product', 'reviewer'])->findOrFail($id);

        return view('submissions.show', [
            'submission' => $submission,
            'ingredientsText' => $this->ingredientsText($submission->ingredients ?? []),
            'categories' => Category::orderBy('name')->pluck('name'),
            'productExists' => Product::where('barcode', $submission->barcode)->exists(),
        ]);
    }

    public function photo(int $id, string $kind): BinaryFileResponse
    {
        $submission = ProductSubmission::findOrFail($id);
        $path = $this->submissions->photoPath($kind === 'frente' ? $submission->front_image : $submission->ingredients_image);
        abort_unless($path !== null, 404);

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function approve(int $id, Request $request)
    {
        $submission = ProductSubmission::where('status', 'pending')->findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|min:2|max:255',
            'brand' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'ingredients' => 'nullable|string|max:10000',
        ], [
            'name.required' => 'El nombre es obligatorio',
            'brand.required' => 'La marca es obligatoria',
            'category.required' => 'La categoría es obligatoria',
        ]);

        if (Product::where('barcode', $submission->barcode)->exists()) {
            Session::flash('feedback.message', 'Ya existe un producto con ese código: rechazá la carga.');
            Session::flash('feedback.type', 'danger');

            return to_route('admin.submissions.show', $id);
        }

        $product = $this->submissions->approve($submission, Auth::user(), [
            'name' => $data['name'],
            'brand' => $data['brand'],
            'category' => $data['category'],
            'ingredients' => $this->parseIngredients($data['ingredients'] ?? ''),
        ]);

        Session::flash('feedback.message', "Producto «{$product->name}» creado con el código {$product->barcode}.");
        Session::flash('feedback.type', 'success');

        return to_route('admin.submissions');
    }

    public function reject(int $id, Request $request)
    {
        $submission = ProductSubmission::where('status', 'pending')->findOrFail($id);
        $data = $request->validate(['note' => 'nullable|string|max:500']);
        $this->submissions->reject($submission, Auth::user(), $data['note'] ?? null);

        Session::flash('feedback.message', 'Carga rechazada.');
        Session::flash('feedback.type', 'info');

        return to_route('admin.submissions');
    }

    /** Un ingrediente por renglón; las trazas empiezan con "puede contener:". */
    private function ingredientsText(array $items): string
    {
        return collect($items)
            ->map(function ($item) {
                $name = is_array($item) ? (string) ($item['nombre'] ?? $item['name'] ?? '') : (string) $item;
                $trace = is_array($item) && ! empty($item['is_trace']);

                return $name === '' ? null : ($trace ? "puede contener: {$name}" : $name);
            })
            ->filter()
            ->implode("\n");
    }

    private function parseIngredients(string $text): array
    {
        return collect(preg_split('/\R/', $text) ?: [])
            ->map(fn ($line) => trim($line))
            ->filter()
            ->map(function ($line) {
                $isTrace = preg_match('/^puede contener\s*:?\s*/iu', $line) === 1;
                $name = trim(preg_replace('/^puede contener\s*:?\s*/iu', '', $line) ?? $line);

                return ['nombre' => $name, 'is_trace' => $isTrace];
            })
            ->filter(fn ($item) => $item['nombre'] !== '')
            ->values()
            ->all();
    }
}
