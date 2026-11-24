<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Profile extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'avatar',
        'avatar_color',
        'user_id',
        'owner_id',
        'share_token',
        'is_main',
        'custom_terms',
    ];

    protected $appends = ['avatar_url'];

    /** La foto se pide a la API con el token; `v` cambia con cada foto nueva. */
    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar || ! str_starts_with($this->avatar, 'avatars/')) {
            return null;
        }

        return url("/api/profiles/{$this->id}/avatar").'?v='.substr(md5($this->avatar), 0, 10);
    }

    protected function casts(): array
    {
        return [
            'is_main' => 'boolean',
            'custom_terms' => 'array',
        ];
    }

    public function user() {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function owner() {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function sharedUsers() {
        return $this->belongsToMany(User::class, 'profile_user')
            ->withPivot('can_edit');
    }

    public function ingredients() {
        return $this->belongsToMany(
            Ingredient::class,
            'ingredient_profile',
            'profile_id',
            'ingredient_id'
        )->withPivot('care');
    }
}
