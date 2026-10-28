<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BlockedDate extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'property_id',
        'start_date',
        'end_date',
        'reason',
        'note',
        'created_by',
        'hospitable_synced_at',
        'hospitable_sync_status',
        'hospitable_sync_error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => DateOnly::class,
            'end_date' => DateOnly::class,
            'hospitable_synced_at' => 'datetime',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    /**
     * Blocks covering any night between $checkIn and $checkOut. end_date is
     * exclusive, the same as a booking's check_out.
     */
    public function scopeCoveringNightsBetween(Builder $query, string $checkIn, string $checkOut): Builder
    {
        return $query->where('start_date', '<', $checkOut)
            ->where('end_date', '>', $checkIn);
    }
}
