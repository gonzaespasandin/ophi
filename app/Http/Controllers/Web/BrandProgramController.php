<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Services\BrandInsightsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Panel: el programa de marcas verificadas (verificación, patrocinio y estadísticas). */
class BrandProgramController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $request->query('filtro');
        $search = trim((string) $request->query('q'));
        $brands = Brand::query()
            ->withCount('products')
            ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
            ->when($filter === 'verificadas', fn ($query) => $query->whereNotNull('verified_at'))
            ->when($filter === 'patrocinan', fn ($query) => $query->sponsoring())
            ->orderByRaw('verified_at is null')
            ->orderByDesc('products_count')
            ->paginate(25)
            ->withQueryString();

        return view('brand-program.index', ['brands' => $brands, 'filter' => $filter, 'search' => $search]);
    }

    public function show(Request $request, int $id, BrandInsightsService $insights): View
    {
        $brand = Brand::findOrFail($id)->makeVisible(['verified_at', 'description', 'website', 'allergen_policy', 'contact_email', 'sponsored_until']);
        $days = in_array((int) $request->query('dias'), [30, 90, 365], true) ? (int) $request->query('dias') : 90;

        return view('brand-program.show', ['brand' => $brand, 'stats' => $insights->for($brand, $days), 'min' => BrandInsightsService::MIN_HOUSEHOLDS]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $brand = Brand::findOrFail($id);
        $data = $request->validate([
            'verified' => 'nullable|boolean',
            'description' => 'nullable|string|max:1000',
            'website' => 'nullable|url|max:255',
            'allergen_policy' => 'nullable|string|max:2000',
            'contact_email' => 'nullable|email|max:255',
            'sponsored_until' => 'nullable|date|after:today',
        ], [
            'website.url' => 'La web tiene que empezar con https://',
            'sponsored_until.after' => 'El patrocinio tiene que terminar después de hoy',
        ]);
        $verified = (bool) ($data['verified'] ?? false);
        if (! $verified && ! empty($data['sponsored_until'])) {
            return back()->withInput()->withErrors(['sponsored_until' => 'Solo una marca verificada puede patrocinar']);
        }

        $brand->fill([
            'description' => $data['description'] ?? null,
            'website' => $data['website'] ?? null,
            'allergen_policy' => $data['allergen_policy'] ?? null,
            'contact_email' => $data['contact_email'] ?? null,
            'sponsored_until' => $verified ? ($data['sponsored_until'] ?? null) : null,
            // Verificar de nuevo no cambia la fecha de la primera verificación.
            'verified_at' => $verified ? ($brand->verified_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.brand-program.show', $brand->id)->with('status', 'Marca guardada');
    }
}
