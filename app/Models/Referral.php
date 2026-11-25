<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    protected $fillable = ['referrer_id', 'referred_id', 'email_hash', 'referrer_rewarded'];

    protected function casts(): array
    {
        return ['referrer_rewarded' => 'boolean'];
    }
}
