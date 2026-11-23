<x-layouts.dashboard>
    <h1>Cargas de usuarios</h1>
    <p class="text-body-secondary">Productos que los usuarios cargaron con fotos al escanear un código que ophi no tenía. Hasta que los aprobás, solo quien los cargó ve un resultado provisional.</p>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === 'pending']) href="{{ route('admin.submissions') }}">Pendientes ({{ $pendingCount }})</a></li>
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === 'approved']) href="{{ route('admin.submissions', ['estado' => 'approved']) }}">Aprobadas</a></li>
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === 'rejected']) href="{{ route('admin.submissions', ['estado' => 'rejected']) }}">Rechazadas</a></li>
    </ul>

    @if(!count($submissions))
        <p>No hay cargas.</p>
    @else
        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead>
                <tr><th></th><th>Producto</th><th>Código</th><th>Ingredientes leídos</th><th>Usuario</th><th>Fecha</th><th></th></tr>
                </thead>
                <tbody>
                @foreach($submissions as $submission)
                    <tr>
                        <td><img src="{{ route('admin.submissions.photo', [$submission->id, 'ingredientes']) }}" alt="" width="56" height="56" style="object-fit: cover" class="rounded"></td>
                        <td><strong>{{ $submission->name }}</strong><div class="small text-body-secondary">{{ $submission->brand }}</div></td>
                        <td class="font-monospace">{{ $submission->barcode }}</td>
                        <td>{{ $submission->ingredients === null ? 'El OCR no pudo leerlos' : count($submission->ingredients) }}</td>
                        <td class="small">{{ $submission->user?->email }}</td>
                        <td class="text-nowrap">{{ $submission->created_at?->format('d/m/Y H:i') }}</td>
                        <td class="text-end"><a class="btn btn-sm btn-primary" href="{{ route('admin.submissions.show', $submission->id) }}">Revisar</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $submissions->links() }}
    @endif
</x-layouts.dashboard>
