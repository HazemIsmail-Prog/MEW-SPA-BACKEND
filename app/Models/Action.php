<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

#[Fillable(['project_id', 'created_by', 'date', 'authority', 'description', 'notes', 'is_milestone'])]
class Action extends Model
{
    use HasFactory;

    /**
     * @var array<int, string>
     */
    protected $appends = ['can_delete', 'can_edit'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'is_milestone' => 'boolean',
        ];
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function canDelete(): Attribute
    {
        return Attribute::get(fn (): bool => $this->canBeManagedByAuthenticatedUser());
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function canEdit(): Attribute
    {
        return Attribute::get(fn (): bool => $this->canBeManagedByAuthenticatedUser());
    }

    protected function canBeManagedByAuthenticatedUser(): bool
    {
        $user = Auth::user();

        return $user !== null && ($user->hasPermission('actions.update') || $this->created_by === $user->id);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
