<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductSubmission extends Model
{
    protected $fillable = [
        'user_id',
        'barcode',
        'name',
        'brand',
        'ingredients_image',
        'front_image',
        'ingredients',
        'status',
        'product_id',
        'reviewed_by',
        'review_note',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'ingredients' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
