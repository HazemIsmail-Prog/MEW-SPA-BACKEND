<?php

namespace App\Models;

use App\Observers\CorrespondenceObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

#[Fillable(['created_by', 'from_id', 'to_id', 'subject', 'ref_no', 'party_ref_no', 'content', 'notes', 'ref_date', 'party_ref_date', 'alert_after'])]
#[ObservedBy(CorrespondenceObserver::class)]
class Correspondence extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ref_date' => 'date:Y-m-d',
            'party_ref_date' => 'date:Y-m-d',
            'alert_after' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Correspondence $model): void {
            $user = Auth::user();

            if ($user !== null) {
                $model->created_by = $user->id;
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Direction relative to a viewer party when the document involves it
     * (to_id = incoming for that party, from_id = outgoing); otherwise
     * derived from the creator's parties. Falls back to ref presence for
     * legacy rows where neither or both sides match.
     */
    public function derivedType(?int $viewerPartyId = null): string
    {
        if ($viewerPartyId !== null) {
            if ($this->to_id === $viewerPartyId && $this->from_id !== $viewerPartyId) {
                return 'incoming';
            }

            if ($this->from_id === $viewerPartyId && $this->to_id !== $viewerPartyId) {
                return 'outgoing';
            }
        }

        $creator = $this->relationLoaded('creator') ? $this->creator : $this->creator()->first();
        $creatorPartyIds = $creator !== null
            ? $creator->parties->pluck('id')->map(fn ($id): int => (int) $id)->all()
            : [];

        $toIsCreator = in_array($this->to_id, $creatorPartyIds, true);
        $fromIsCreator = in_array($this->from_id, $creatorPartyIds, true);

        if ($toIsCreator && ! $fromIsCreator) {
            return 'incoming';
        }

        if ($fromIsCreator && ! $toIsCreator) {
            return 'outgoing';
        }

        return $this->party_ref_no && ! $this->ref_no ? 'incoming' : 'outgoing';
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'correspondence_user', 'correspondence_id', 'user_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'correspondence_tag', 'correspondence_id', 'tag_id');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_correspondence', 'correspondence_id', 'project_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'from_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'to_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(Step::class, 'correspondence_id');
    }

    public function uncompletedSteps(): HasMany
    {
        return $this->hasMany(Step::class, 'correspondence_id')->where('is_completed', false);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'correspondence_id');
    }

    public function parentRelations(): HasMany
    {
        return $this->hasMany(CorrespondenceRelation::class, 'child_id');
    }

    public function childRelations(): HasMany
    {
        return $this->hasMany(CorrespondenceRelation::class, 'parent_id');
    }

    /**
     * @return BelongsToMany<Correspondence, $this>
     */
    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(Correspondence::class, 'correspondence_relations', 'child_id', 'parent_id')
            ->withTimestamps()
            ->orderBy('correspondences.created_at')
            ->orderBy('correspondences.id');
    }

    /**
     * @return BelongsToMany<Correspondence, $this>
     */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(Correspondence::class, 'correspondence_relations', 'parent_id', 'child_id')
            ->withTimestamps()
            ->orderBy('correspondences.created_at')
            ->orderBy('correspondences.id');
    }

    /**
     * Ids of this correspondence and every descendant at all levels.
     *
     * @return array<int, int>
     */
    public function subtreeIds(): array
    {
        $ids = [(int) $this->id];
        $seen = [(int) $this->id => true];
        $queue = [(int) $this->id];

        while ($queue !== []) {
            $currentId = array_shift($queue);

            foreach (CorrespondenceRelation::query()->where('parent_id', $currentId)->pluck('child_id') as $childId) {
                $childId = (int) $childId;

                if (! isset($seen[$childId])) {
                    $seen[$childId] = true;
                    $ids[] = $childId;
                    $queue[] = $childId;
                }
            }
        }

        return $ids;
    }

    /**
     * Ids of every descendant at all levels (excluding this correspondence).
     *
     * @return array<int, int>
     */
    public function descendantIds(): array
    {
        return array_slice($this->subtreeIds(), 1);
    }

    /**
     * Ids of every ancestor at all levels (excluding this correspondence;
     * a DAG has no single chain, so the order is breadth-first discovery).
     *
     * @return array<int, int>
     */
    public function ancestorIds(): array
    {
        $ids = [];
        $seen = [(int) $this->id => true];
        $queue = [(int) $this->id];

        while ($queue !== []) {
            $currentId = array_shift($queue);

            foreach (CorrespondenceRelation::query()->where('child_id', $currentId)->pluck('parent_id') as $parentId) {
                $parentId = (int) $parentId;

                if (! isset($seen[$parentId])) {
                    $seen[$parentId] = true;
                    $ids[] = $parentId;
                    $queue[] = $parentId;
                }
            }
        }

        return $ids;
    }

    public function hasAncestor(int $ancestorId): bool
    {
        return in_array($ancestorId, $this->ancestorIds(), true);
    }
}
