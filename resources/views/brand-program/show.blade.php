<x-layouts.dashboard>
    <a href="{{ route('admin.brand-program') }}" class="small">← Marcas verificadas</a>
    <h1 class="mt-2">{{ $brand->name }}</h1>
    @if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif

    <h2 class="h5 mt-4">Estadísticas</h2>
    <p class="text-body-secondary small">
        Todo agregado y anónimo: no se muestra quién escaneó. Las restricciones de los hogares aparecen solo con al menos {{ $min }} hogares.
    </p>
    <ul class="nav nav-tabs mb-3">
        @foreach([30, 90, 365] as $range)
            <li class="nav-item"><a @class(['nav-link', 'active' => $stats['days'] === $range]) href="{{ route('admin.brand-program.show', [$brand->id, 'dias' => $range]) }}">Últimos {{ $range }} días</a></li>
        @endforeach
    </ul>
    <div class="row g-3 mb-3">
        @foreach([
            ['Escaneos', $stats['scans']],
            ['Hogares que escanearon', $stats['households']],
            ['Veces "no apto"', $stats['unsafe_percent'] === null ? '—' : $stats['unsafe_percent'].' %'],
            ['En favoritos', $stats['favorites']],
            ['Productos (con ingredientes)', $stats['products'].' ('.$stats['products_with_ingredients'].')'],
            ['Reportes abiertos', $stats['open_reports']],
        ] as [$label, $value])
            <div class="col-6 col-lg-4">
                <div class="border rounded p-3 h-100">
                    <div class="small text-body-secondary">{{ $label }}</div>
                    <div class="fs-4 fw-semibold">{{ $value }}</div>
                </div>
            </div>
        @endforeach
    </div>
    <h3 class="h6">Qué evitan los hogares que escanean sus productos</h3>
    @if($stats['restrictions'] === null)
        <p class="text-body-secondary">Todavía hay menos de {{ $min }} hogares: no se muestra para cuidar la privacidad.</p>
    @else
        <ul>
            @foreach($stats['restrictions'] as $row)
                <li>{{ $row['name'] }}: {{ $row['percent'] }} %</li>
            @endforeach
        </ul>
    @endif

    <h2 class="h5 mt-4">Verificación y patrocinio</h2>
    <form method="post" action="{{ route('admin.brand-program.update', $brand->id) }}" class="row g-3" style="max-width: 48rem">
        @csrf
        <div class="col-12 form-check ms-2">
            <input class="form-check-input" type="checkbox" name="verified" value="1" id="verified" @checked(old('verified', $brand->verified))>
            <label class="form-check-label" for="verified">
                Marca verificada @if($brand->verified_at)<span class="text-body-secondary small">(desde el {{ $brand->verified_at->format('d/m/Y') }})</span>@endif
            </label>
        </div>
        <div class="col-12">
            <label class="form-label" for="description">Descripción (se ve en la app)</label>
            <textarea class="form-control @error('description') is-invalid @enderror" name="description" id="description" rows="2" maxlength="1000">{{ old('description', $brand->description) }}</textarea>
        </div>
        <div class="col-12">
            <label class="form-label" for="allergen_policy">Información de alérgenos que declara la marca (plantas compartidas, contaminación cruzada)</label>
            <textarea class="form-control @error('allergen_policy') is-invalid @enderror" name="allergen_policy" id="allergen_policy" rows="3" maxlength="2000">{{ old('allergen_policy', $brand->allergen_policy) }}</textarea>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="website">Web</label>
            <input class="form-control @error('website') is-invalid @enderror" name="website" id="website" value="{{ old('website', $brand->website) }}" placeholder="https://">
            @error('website')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="col-md-6">
            <label class="form-label" for="contact_email">Contacto (no se muestra en la app)</label>
            <input class="form-control @error('contact_email') is-invalid @enderror" name="contact_email" id="contact_email" type="email" value="{{ old('contact_email', $brand->contact_email) }}">
        </div>
        <div class="col-md-6">
            <label class="form-label" for="sponsored_until">Patrocina hasta</label>
            <input class="form-control @error('sponsored_until') is-invalid @enderror" name="sponsored_until" id="sponsored_until" type="date" value="{{ old('sponsored_until', $brand->sponsored_until?->format('Y-m-d')) }}">
            @error('sponsored_until')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text">Vacío: no patrocina.</div>
        </div>
        <div class="col-12"><button class="btn btn-primary">Guardar</button></div>
    </form>
</x-layouts.dashboard>
