<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Días de premium de regalo (por ejemplo, por invitar o ser invitado). */
class PremiumGrant extends Model
{
    protected $fillable = ['user_id', 'days', 'reason', 'referral_id', 'starts_at', 'ends_at', 'deferred_at'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'deferred_at' => 'datetime'];
    }
}
