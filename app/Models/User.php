<?php

namespace App\Models;

use App\Services\PremiumGrantService;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

class User extends Authenticatable implements CanResetPasswordContract
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, CanResetPassword;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'link_code',
        'referral_code',
    ];

    protected $appends = [
        'role_names',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }


    /**
     * Obtiene el perfil medico propio del usuario.
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class, 'owner_id');
    }

    /**
     * Los perfiles que esta cuenta ve al escanear: los suyos y los que otra
     * cuenta le compartió.
     */
    public function visibleProfiles(): Builder
    {
        return Profile::query()->where(function (Builder $query) {
            $query->where('owner_id', $this->id)
                ->orWhere('user_id', $this->id)
                ->orWhereHas('sharedUsers', fn (Builder $shared) => $shared->where('users.id', $this->id));
        });
    }

    /**
     * Los perfiles que cuentan al escanear: los visibles menos los que esta
     * cuenta ocultó.
     */
    public function scanProfiles(): Builder
    {
        return $this->visibleProfiles()->whereNotIn('profiles.id', fn ($hidden) => $hidden->select('profile_id')->from('hidden_profiles')->where('user_id', $this->id));
    }

    /** @return array<int, int> los perfiles que esta cuenta ocultó */
    public function hiddenProfileIds(): array
    {
        return \Illuminate\Support\Facades\DB::table('hidden_profiles')->where('user_id', $this->id)->pluck('profile_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Avisos de la app (tabla notifications propia; no las de Laravel de Notifiable). */
    public function appNotifications(): BelongsToMany
    {
        return $this->belongsToMany(Notification::class, 'user_notification')->withPivot(['is_read', 'is_archived']);
    }

    public function sharedProfiles(): BelongsToMany
    {
        return $this->belongsToMany(Profile::class, 'profile_user')
            ->withPivot('can_edit');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    public function getRoleNamesAttribute(): array
    {
        if (! Schema::hasTable('role_user') || ! Schema::hasTable('roles')) {
            return array_values(array_filter([$this->attributes['role'] ?? null]));
        }

        if ($this->relationLoaded('roles')) {
            return $this->roles->pluck('name')->values()->toArray();
        }

        return $this->roles()->pluck('name')->values()->toArray();
    }

    public function hasRole(string $role): bool
    {
        if (($this->attributes['role'] ?? null) === $role) {
            return true;
        }

        return in_array($role, $this->role_names, true);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function isPremium(): bool
    {
        // Premium pago o, si no, un regalo vigente (por ejemplo, por una invitación).
        return $this->hasPaidPremium() || app(PremiumGrantService::class)->active($this, false) !== null;
    }

    /** Premium por suscripción (Google Play o la web), sin contar regalos. */
    public function hasPaidPremium(): bool
    {
        $subscription = $this->relationLoaded('subscription')
            ? $this->subscription
            : $this->subscription()->with('plan')->first();

        if (! $subscription) {
            return false;
        }

        // Vencida por fecha ya no cuenta, aunque la tarea periódica todavía no la haya pasado a gratis.
        $end = $subscription->subscription_end_timestamp;
        if ($end && $end->isPast()) {
            return false;
        }

        if ((int) $subscription->plan_id === 2) {
            return true;
        }

        return strtolower((string) ($subscription->plan?->name ?? '')) === 'premium';
    }

    /**
     * Enviar notificación personalizada de reset de contraseña
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ResetPasswordNotification($token));
    }
}
