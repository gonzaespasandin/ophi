<x-layouts.dashboard>
    <h1>Marcas verificadas</h1>
    <p class="text-body-secondary">
        Las marcas verificadas confirman sus envases y su información de alérgenos. En la app tienen sello y página propia,
        y pueden patrocinar: un producto suyo primero en las alternativas y en su categoría, siempre marcado como patrocinado
        y solo entre los productos aptos para cada hogar.
    </p>

    <form class="row g-2 mb-3" method="get" action="{{ route('admin.brand-program') }}">
        <div class="col-12 col-md-6"><input class="form-control" type="search" name="q" value="{{ $search }}" placeholder="Buscar marca" aria-label="Buscar marca"></div>
        <div class="col-8 col-md-4">
            <select class="form-select" name="filtro" aria-label="Filtrar">
                <option value="" @selected(!$filter)>Todas</option>
                <option value="verificadas" @selected($filter === 'verificadas')>Verificadas</option>
                <option value="patrocinan" @selected($filter === 'patrocinan')>Patrocinando ahora</option>
            </select>
        </div>
        <div class="col-4 col-md-2"><button class="btn btn-secondary w-100">Filtrar</button></div>
    </form>

    @if(!count($brands))
        <p>No se encontraron marcas.</p>
    @else
        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead><tr><th>Marca</th><th class="text-end">Productos</th><th>Estado</th><th></th></tr></thead>
                <tbody>
                @foreach($brands as $brand)
                    <tr>
                        <td>{{ $brand->name }}</td>
                        <td class="text-end">{{ $brand->products_count }}</td>
                        <td>
                            @if($brand->sponsored)<span class="badge text-bg-success">Patrocina</span>@endif
                            @if($brand->verified)<span class="badge text-bg-primary">Verificada</span>@else<span class="text-body-secondary small">—</span>@endif
                        </td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.brand-program.show', $brand->id) }}">Ver</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $brands->links() }}
    @endif
</x-layouts.dashboard>
