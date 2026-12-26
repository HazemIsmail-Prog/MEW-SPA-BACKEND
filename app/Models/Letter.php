<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

#[Fillable(['user_id', 'code', 'internal', 'official', 'has_attachments', 'preferred_pages', 'address', 'prefix', 'suffix', 'sender', 'receiver', 'attention_prefix', 'attention_to', 'attention_suffix', 'subject', 'copyTo', 'body'])]
class Letter extends Model
{
    use HasFactory;

    protected $table = 'generated_correspondences';

    /**
     * @var array<int, string>
     */
    protected $appends = ['suffix'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'code' => 'boolean',
            'preferred_pages' => 'integer',
            'internal' => 'boolean',
            'official' => 'boolean',
            'has_attachments' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Letter $model): void {
            if ($model->user_id === null && Auth::id() !== null) {
                $model->user_id = Auth::id();
            }
        });
    }

    /**
     * @return Attribute<string, never>
     */
    protected function suffix(): Attribute
    {
        return Attribute::get(fn (): string => $this->attributes['suffix'] ?? ($this->prefix === 'السادة' ? 'المحترمين' : 'المحترم'));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
