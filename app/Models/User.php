<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'username', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function parties(): BelongsToMany
    {
        return $this->belongsToMany(Party::class, 'party_user')->withPivot('is_current');
    }

    /**
     * The active party: the membership flagged is_current on the pivot
     * (falling back to the first membership). Read-only accessor kept so
     * existing `$user->party_id` reads keep working without a column.
     */
    protected function partyId(): Attribute
    {
        return Attribute::get(function (): ?int {
            if ($this->relationLoaded('parties')) {
                $current = $this->parties->first(fn (Party $party): bool => (bool) $party->pivot->is_current);

                return $current?->id ?? $this->parties->first()?->id;
            }

            $current = $this->parties()->wherePivot('is_current', true)->first();

            return $current?->id ?? $this->parties()->first()?->id;
        });
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    public function followedCorrespondences(): BelongsToMany
    {
        // Pivot table/columns keep their historical `document_*` names.
        return $this->belongsToMany(Correspondence::class, 'correspondence_user', 'user_id', 'correspondence_id');
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->relationLoaded('permissions')) {
            return $this->permissions->contains('name', $permission);
        }

        return $this->permissions()->where('name', $permission)->exists();
    }

    public function canViewAllFollowUps(): bool
    {
        return $this->hasPermission('followups.viewAll');
    }

    public function letters(): HasMany
    {
        return $this->hasMany(Letter::class);
    }

    public function vacations(): HasMany
    {
        return $this->hasMany(Vacation::class);
    }

    public function snippets(): HasMany
    {
        return $this->hasMany(Snippet::class);
    }
}
