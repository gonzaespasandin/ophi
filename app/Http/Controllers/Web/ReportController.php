<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Report;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;

/** Los errores que reportan los usuarios desde la ficha de producto. */
class ReportController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('estado') === 'resolved' ? 'resolved' : 'published';

        return view('reports.index', [
            'status' => $status,
            'reports' => Report::with(['user', 'product'])->where('status', $status)->latest()->paginate(20)->withQueryString(),
            'openCount' => Report::where('status', 'published')->count(),
            'reasons' => Report::REASONS,
        ]);
    }

    public function resolve(int $id)
    {
        $report = Report::findOrFail($id);
        $report->update(['status' => 'resolved']);

        Session::flash('feedback.message', 'Reporte marcado como resuelto.');
        Session::flash('feedback.type', 'success');

        return to_route('admin.reports');
    }
}
