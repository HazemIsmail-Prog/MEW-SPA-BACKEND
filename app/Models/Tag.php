<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'is_active'])]
class Tag extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function correspondences(): BelongsToMany
    {
        // Pivot table/columns keep their historical `document_*` names.
        return $this->belongsToMany(Correspondence::class, 'correspondence_tag', 'tag_id', 'correspondence_id');
    }
}
