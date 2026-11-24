<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un paso del embudo de premium. No guarda quién fue. */
class MetricEvent extends Model
{
    public const UPDATED_AT = null;

    public const NAMES = ['paywall_view', 'paywall_cta', 'purchase'];
    public const REASONS = ['profiles', 'history', 'sharing', 'offline', 'plans'];
    public const RESULTS = ['success', 'canceled', 'pending', 'failed'];

    protected $fillable = ['name', 'reason', 'period', 'result', 'platform'];
}
