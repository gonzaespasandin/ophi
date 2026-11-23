<x-layouts.dashboard>
    <h1>Reportes de productos</h1>
    <p class="text-body-secondary">Errores que los usuarios marcaron desde la ficha de producto de la app.</p>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === 'published']) href="{{ route('admin.reports') }}">Abiertos ({{ $openCount }})</a></li>
        <li class="nav-item"><a @class(['nav-link', 'active' => $status === 'resolved']) href="{{ route('admin.reports', ['estado' => 'resolved']) }}">Resueltos</a></li>
    </ul>

    @if(!count($reports))
        <p>No hay reportes.</p>
    @else
        <div class="table-responsive">
            <table class="table table-striped align-middle">
                <thead>
                <tr><th>Fecha</th><th>Producto</th><th>Motivo</th><th>Comentario</th><th>Usuario</th><th></th></tr>
                </thead>
                <tbody>
                @foreach($reports as $report)
                    <tr>
                        <td class="text-nowrap">{{ $report->created_at?->format('d/m/Y H:i') }}</td>
                        <td>
                            @if($report->product)
                                <a href="{{ route('admin.products.edit', $report->product->id) }}">{{ $report->product->name }}</a>
                                <div class="small text-body-secondary">{{ $report->product->barcode }}</div>
                            @else
                                <span class="text-body-secondary">{{ $report->title }}</span>
                            @endif
                        </td>
                        <td>{{ $reasons[$report->reason] ?? $report->title }}</td>
                        <td style="max-width: 28rem">{{ $report->body }}</td>
                        <td class="small">{{ $report->user?->email ?? '—' }}</td>
                        <td class="text-end">
                            @if($report->status === 'published')
                                <form action="{{ route('admin.reports.resolve', $report->id) }}" method="post">
                                    @csrf
                                    <button class="btn btn-sm btn-success">Resuelto</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        {{ $reports->links() }}
    @endif
</x-layouts.dashboard>
