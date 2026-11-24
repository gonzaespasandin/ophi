<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetricEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Las apps cuentan los pasos del embudo de premium; acá solo se suman. */
class MetricEventController extends Controller
{
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'name' => ['required', Rule::in(MetricEvent::NAMES)],
            'reason' => ['nullable', Rule::in(MetricEvent::REASONS)],
            'period' => ['nullable', Rule::in(['monthly', 'annual'])],
            'result' => ['nullable', Rule::in(MetricEvent::RESULTS)],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
        ]);

        MetricEvent::create($data);

        return response()->noContent();
    }
}
