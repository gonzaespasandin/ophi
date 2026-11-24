<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Brand extends Model
{
    protected $fillable = ['name', 'verified_at', 'description', 'website', 'allergen_policy', 'contact_email', 'sponsored_until'];

    /** La marca viaja con cada producto: solo lo liviano. La página de la marca muestra el resto. */
    protected $hidden = ['verified_at', 'description', 'website', 'allergen_policy', 'contact_email', 'sponsored_until'];

    protected $appends = ['verified', 'sponsored'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'sponsored_until' => 'datetime'];
    }

    public function products(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function getVerifiedAttribute(): bool
    {
        return $this->verified_at !== null;
    }

    /** Solo una marca verificada patrocina, y mientras dure el acuerdo. */
    public function getSponsoredAttribute(): bool
    {
        return $this->verified_at !== null && $this->sponsored_until !== null && $this->sponsored_until->isFuture();
    }

    public function scopeSponsoring(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at')->where('sponsored_until', '>', now());
    }
}
