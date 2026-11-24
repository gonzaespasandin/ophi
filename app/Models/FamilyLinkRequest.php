<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FamilyLinkRequest extends Model
{
    protected $fillable = ['requester_id', 'target_id', 'status', 'via', 'responded_at', 'resend_count', 'last_sent_at'];

    protected function casts(): array
    {
        return ['responded_at' => 'datetime', 'last_sent_at' => 'datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_id');
    }
}
