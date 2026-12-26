<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

#[Fillable(['user_id', 'start_date', 'end_date', 'reason', 'type'])]
class Vacation extends Model
{
    use HasFactory;

    /**
     * @var array<int, string>
     */
    protected $appends = [
        'is_current',
        'is_future',
        'is_past',
        'formatted_start_date',
        'formatted_end_date',
        'can_delete',
        'can_update',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
        ];
    }

    protected function startDateCarbon(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->start_date);
    }

    protected function endDateCarbon(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $this->end_date);
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function isCurrent(): Attribute
    {
        return Attribute::get(function (): bool {
            $today = now()->startOfDay();

            return $this->startDateCarbon()->startOfDay()->lte($today)
                && $this->endDateCarbon()->endOfDay()->gte($today);
        });
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function isFuture(): Attribute
    {
        return Attribute::get(fn (): bool => $this->startDateCarbon()->startOfDay()->gt(now()->startOfDay()));
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function isPast(): Attribute
    {
        return Attribute::get(fn (): bool => $this->endDateCarbon()->endOfDay()->lt(now()->endOfDay()));
    }

    /**
     * @return Attribute<string, never>
     */
    protected function formattedStartDate(): Attribute
    {
        return Attribute::get(fn (): string => $this->startDateCarbon()->format('Y-m-d'));
    }

    /**
     * @return Attribute<string, never>
     */
    protected function formattedEndDate(): Attribute
    {
        return Attribute::get(fn (): string => $this->endDateCarbon()->format('Y-m-d'));
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function canDelete(): Attribute
    {
        return Attribute::get(fn (): bool => Auth::user()?->hasPermission('vacations.delete') ?? false);
    }

    /**
     * @return Attribute<bool, never>
     */
    protected function canUpdate(): Attribute
    {
        return Attribute::get(fn (): bool => Auth::user()?->hasPermission('vacations.update') ?? false);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
