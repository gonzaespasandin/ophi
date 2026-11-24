<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\MetricEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** El embudo de premium de las apps: de cada aviso, cuántos lo tocaron y cuántos compraron. */
class MetricsController extends Controller
{
    public const RANGES = [7, 30, 90];

    public function index(Request $request): View
    {
        $days = in_array((int) $request->query('dias'), self::RANGES, true) ? (int) $request->query('dias') : 30;
        $since = now()->subDays($days);

        $counts = MetricEvent::where('created_at', '>=', $since)
            ->select('name', 'reason', 'result', DB::raw('COUNT(*) as total'))
            ->groupBy('name', 'reason', 'result')
            ->get();

        $count = fn (string $name, ?string $reason = null, ?string $result = null) => (int) $counts
            ->where('name', $name)
            ->when($reason !== null, fn ($rows) => $rows->where('reason', $reason))
            ->when($result !== null, fn ($rows) => $rows->where('result', $result))
            ->sum('total');

        $row = fn (?string $reason) => [
            'views' => $count('paywall_view', $reason),
            'taps' => $count('paywall_cta', $reason),
            'purchases' => $count('purchase', $reason, 'success'),
        ];

        $funnel = collect(MetricEvent::REASONS)->mapWithKeys(fn ($reason) => [$reason => $row($reason)]);

        $periods = MetricEvent::where('created_at', '>=', $since)
            ->where('name', 'purchase')->where('result', 'success')
            ->select('period', DB::raw('COUNT(*) as total'))
            ->groupBy('period')
            ->pluck('total', 'period');

        $trials = DB::table('payments')->where('method', 'google_play')->where('type', 'trial')->where('created_at', '>=', $since)->count();

        return view('metrics.index', [
            'days' => $days,
            'ranges' => self::RANGES,
            'total' => $row(null),
            'funnel' => $funnel,
            'periods' => $periods,
            'trials' => $trials,
            'labels' => [
                'profiles' => 'Sumar perfiles',
                'history' => 'Historial completo',
                'sharing' => 'Compartir perfiles',
                'offline' => 'Sin conexión',
                'plans' => 'Pantalla de planes',
            ],
        ]);
    }
}
