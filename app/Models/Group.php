<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Un grupo de personas de una cuenta: el Hogar, un grupo o un evento con fecha de fin. */
class Group extends Model
{
    public const HOME = 'home';
    public const GROUP = 'group';
    public const EVENT = 'event';

    protected $fillable = ['owner_id', 'name', 'kind', 'ends_at', 'is_active'];

    protected function casts(): array
    {
        return ['ends_at' => 'datetime', 'is_active' => 'boolean'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function profiles(): BelongsToMany
    {
        return $this->belongsToMany(Profile::class, 'group_profile');
    }

    public function isHome(): bool
    {
        return $this->kind === self::HOME;
    }

    /** Un evento que ya terminó: no cuenta al escanear y se borra solo. */
    public function isExpired(): bool
    {
        return $this->kind === self::EVENT && $this->ends_at !== null && $this->ends_at->isPast();
    }
}
