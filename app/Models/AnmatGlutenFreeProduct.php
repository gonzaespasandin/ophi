<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnmatGlutenFreeProduct extends Model
{
    protected $fillable = ['anmat_id', 'rnpa', 'rnpa_key', 'brand', 'fantasy_name', 'denomination', 'product_type', 'status', 'seen_at'];

    protected function casts(): array
    {
        return ['seen_at' => 'datetime'];
    }

    public function isCurrent(): bool
    {
        return mb_strtoupper($this->status) === 'VIGENTE';
    }

    public function toPublicArray(): array
    {
        return [
            'rnpa' => $this->rnpa,
            'brand' => $this->brand,
            'fantasy_name' => $this->fantasy_name === 'NO REGISTRA' ? null : $this->fantasy_name,
            'denomination' => $this->denomination,
            'product_type' => $this->product_type,
            'status' => $this->status,
            'current' => $this->isCurrent(),
        ];
    }
}
