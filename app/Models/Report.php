<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Report extends Model
{
    /** Motivos que ofrecen las apps al reportar un producto. */
    public const REASONS = [
        'wrong_ingredients' => 'Los ingredientes no coinciden con el envase',
        'missing_allergen' => 'Falta un alérgeno o una traza',
        'wrong_product' => 'El código corresponde a otro producto',
        'wrong_verdict' => 'El resultado no es correcto para mi perfil',
        'other' => 'Otro problema',
    ];

    protected $fillable = [
        'user_id',
        'product_id',
        'reason',
        'title',
        'body',
        'status',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
