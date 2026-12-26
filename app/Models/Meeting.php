<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['title', 'date', 'start_time', 'end_time', 'location', 'attendees', 'notes', 'agenda'])]
class Meeting extends Model
{
    use HasFactory;

    /**
     * @var array<int, string>
     */
    protected $appends = ['formatted_date', 'formatted_start_time', 'formatted_end_time'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'start_time' => 'datetime:H:i',
            'end_time' => 'datetime:H:i',
        ];
    }

    /**
     * @return Attribute<?string, never>
     */
    protected function formattedDate(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->date !== null ? CarbonImmutable::parse((string) $this->date)->format('Y-m-d') : null);
    }

    /**
     * @return Attribute<?string, never>
     */
    protected function formattedStartTime(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->start_time !== null ? CarbonImmutable::parse((string) $this->start_time)->format('H:i') : null);
    }

    /**
     * @return Attribute<?string, never>
     */
    protected function formattedEndTime(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->end_time !== null ? CarbonImmutable::parse((string) $this->end_time)->format('H:i') : null);
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_meeting');
    }
}
