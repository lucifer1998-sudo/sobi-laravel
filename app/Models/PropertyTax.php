<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One of a listing's taxes on direct bookings, as Hospitable lists it.
 */
class PropertyTax extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'property_id',
        'hospitable_id',
        'name',
        'jurisdictional_name',
        'tax_type',
        'jurisdiction_type',
        'rate',
        'subjects',
        'max_nights',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'float',
            'subjects' => 'array',
            'max_nights' => 'integer',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
