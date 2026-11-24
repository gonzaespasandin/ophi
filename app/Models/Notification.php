<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'kind',
        'product_id',
        'anmat_recall_id',
        'title',
        'body',
        'data',
        'date',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
            'data' => 'array',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function recall()
    {
        return $this->belongsTo(AnmatRecall::class, 'anmat_recall_id');
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_notification')
            ->withPivot(['is_read', 'is_archived']);
    }
}
