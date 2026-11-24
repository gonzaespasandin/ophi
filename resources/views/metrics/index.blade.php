<x-layouts.dashboard>
    <h1>Métricas de premium</h1>
    <p class="text-body-secondary">
        Lo que pasa con cada aviso de premium en las apps: cuántas veces se vio, cuántas se tocó el botón y cuántas terminaron en compra.
        No se guarda quién fue. Los cierres inesperados de la app se ven en Google Play Console (Android vitals).
    </p>

    <ul class="nav nav-tabs mb-3">
        @foreach($ranges as $range)
            <li class="nav-item"><a @class(['nav-link', 'active' => $days === $range]) href="{{ route('admin.metrics', ['dias' => $range]) }}">Últimos {{ $range }} días</a></li>
        @endforeach
    </ul>

    <div class="row g-3 mb-4">
        @foreach([['Avisos vistos', $total['views']], ['Botón tocado', $total['taps']], ['Compras', $total['purchases']], ['Pruebas gratis iniciadas', $trials]] as [$label, $value])
            <div class="col-6 col-lg-3">
                <div class="border rounded p-3 h-100">
                    <div class="small text-body-secondary">{{ $label }}</div>
                    <div class="fs-3 fw-semibold">{{ number_format($value, 0, ',', '.') }}</div>
                </div>
            </div>
        @endforeach
    </div>

    <h2 class="h5">Por motivo</h2>
    <div class="table-responsive mb-4">
        <table class="table table-striped align-middle">
            <thead>
            <tr><th>Aviso</th><th class="text-end">Vistos</th><th class="text-end">Tocaron</th><th class="text-end">Compraron</th><th class="text-end">Conversión</th></tr>
            </thead>
            <tbody>
            @foreach($funnel as $reason => $row)
                <tr>
                    <td>{{ $labels[$reason] ?? $reason }}</td>
                    <td class="text-end">{{ $row['views'] }}</td>
                    <td class="text-end">{{ $row['taps'] }}</td>
                    <td class="text-end">{{ $row['purchases'] }}</td>
                    <td class="text-end">{{ $row['views'] ? number_format($row['purchases'] * 100 / $row['views'], 1, ',', '.') . ' %' : '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    <h2 class="h5">Compras por período</h2>
    <p>Anual: <strong>{{ $periods['annual'] ?? 0 }}</strong> · Mensual: <strong>{{ $periods['monthly'] ?? 0 }}</strong></p>
</x-layouts.dashboard>
