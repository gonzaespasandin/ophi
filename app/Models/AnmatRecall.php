<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnmatRecall extends Model
{
    protected $fillable = ['anmat_id', 'niur', 'brands', 'denominations', 'rnpas', 'lots', 'company', 'reason', 'status', 'url'];

    protected function casts(): array
    {
        return ['brands' => 'array', 'denominations' => 'array', 'rnpas' => 'array'];
    }

    public function isActive(): bool
    {
        return ! str_contains(mb_strtolower($this->status), 'finaliz');
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'niur' => $this->niur,
            'brands' => $this->brands,
            'denominations' => $this->denominations,
            'lots' => $this->lots,
            'reason' => $this->reason,
            'status' => $this->status,
            'active' => $this->isActive(),
            'url' => $this->url,
        ];
    }
}
