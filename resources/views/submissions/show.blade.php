<x-layouts.dashboard>
    <a href="{{ route('admin.submissions') }}">&larr; Cargas de usuarios</a>
    <h1 class="mt-2">{{ $submission->name }} <small class="text-body-secondary">{{ $submission->brand }}</small></h1>
    <p>Código <span class="font-monospace">{{ $submission->barcode }}</span> · cargado por {{ $submission->user?->email }} el {{ $submission->created_at?->format('d/m/Y H:i') }}</p>

    <div class="row g-4">
        <div class="col-12 col-lg-5">
            <h2 class="h5">Foto de los ingredientes</h2>
            <a href="{{ route('admin.submissions.photo', [$submission->id, 'ingredientes']) }}" target="_blank">
                <img src="{{ route('admin.submissions.photo', [$submission->id, 'ingredientes']) }}" alt="Ingredientes" class="img-fluid rounded border">
            </a>
            @if($submission->front_image)
                <h2 class="h5 mt-3">Frente del envase</h2>
                <a href="{{ route('admin.submissions.photo', [$submission->id, 'frente']) }}" target="_blank">
                    <img src="{{ route('admin.submissions.photo', [$submission->id, 'frente']) }}" alt="Frente" class="img-fluid rounded border">
                </a>
            @endif
        </div>

        <div class="col-12 col-lg-7">
            @if($submission->status !== 'pending')
                <div class="alert alert-secondary">
                    {{ $submission->status === 'approved' ? 'Aprobada' : 'Rechazada' }}
                    @if($submission->reviewer) por {{ $submission->reviewer->email }} @endif
                    el {{ $submission->reviewed_at?->format('d/m/Y H:i') }}.
                    @if($submission->product) <a href="{{ route('admin.products.edit', $submission->product->id) }}">Ver producto</a>. @endif
                    @if($submission->review_note) Nota: {{ $submission->review_note }} @endif
                </div>
            @else
                @if($productExists)
                    <div class="alert alert-warning">Ya existe un producto con este código. Rechazá la carga.</div>
                @endif
                <form action="{{ route('admin.submissions.approve', $submission->id) }}" method="post" class="card card-body mb-3">
                    @csrf
                    <h2 class="h5">Aprobar y crear el producto</h2>
                    <div class="mb-2">
                        <label class="form-label" for="name">Nombre</label>
                        <input @class(['form-control', 'is-invalid' => $errors->has('name')]) id="name" name="name" value="{{ old('name', $submission->name) }}" required>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="brand">Marca</label>
                        <input @class(['form-control', 'is-invalid' => $errors->has('brand')]) id="brand" name="brand" value="{{ old('brand', $submission->brand) }}" required>
                        @error('brand')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-2">
                        <label class="form-label" for="category">Categoría</label>
                        <input @class(['form-control', 'is-invalid' => $errors->has('category')]) id="category" name="category" list="categories" value="{{ old('category') }}" required>
                        <datalist id="categories">@foreach($categories as $category)<option value="{{ $category }}">@endforeach</datalist>
                        @error('category')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ingredients">Ingredientes (uno por renglón; las trazas empiezan con «puede contener:»)</label>
                        <textarea class="form-control font-monospace" id="ingredients" name="ingredients" rows="12">{{ old('ingredients', $ingredientsText) }}</textarea>
                        @if($submission->ingredients === null)
                            <div class="form-text text-warning-emphasis">El OCR no pudo leer la foto: copiá los ingredientes a mano.</div>
                        @endif
                    </div>
                    <button class="btn btn-success" @disabled($productExists)>Aprobar y crear producto</button>
                </form>

                <form action="{{ route('admin.submissions.reject', $submission->id) }}" method="post" class="card card-body">
                    @csrf
                    <h2 class="h5">Rechazar</h2>
                    <input class="form-control mb-2" name="note" maxlength="500" placeholder="Motivo (opcional): foto ilegible, producto duplicado...">
                    <button class="btn btn-outline-danger">Rechazar carga</button>
                </form>
            @endif
        </div>
    </div>
</x-layouts.dashboard>
