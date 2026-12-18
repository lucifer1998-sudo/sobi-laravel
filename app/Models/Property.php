<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Property extends Model
{
    use HasFactory;

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'string';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * Default values for new properties. New listings go live unless turned off.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'listed' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'parent_id',
        'name',
        'public_name',
        'picture_url',
        'video_url',
        'timezone_offset',
        'listed',
        'currency',
        'summary',
        'description',
        'house_rules_text',
        'checkin_time',
        'checkout_time',
        'property_type',
        'room_type',
        'calendar_restricted',
        'address_number',
        'address_street',
        'address_city',
        'address_state',
        'address_postcode',
        'address_country_code',
        'address_country_name',
        'address_display',
        'show_street_number',
        'latitude',
        'longitude',
        'capacity_max',
        'capacity_bedrooms',
        'capacity_beds',
        'capacity_bathrooms',
        'min_rent_age',
        'host_user_id',
        'hospitable_status',
        'hospitable_imported_at',
        'hospitable_seen_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'listed' => 'boolean',
            'hospitable_imported_at' => 'datetime',
            'hospitable_seen_at' => 'datetime',
            'calendar_restricted' => 'boolean',
            'show_street_number' => 'boolean',
            'latitude' => 'double',
            'longitude' => 'double',
            'checkin_time' => 'string',
            'checkout_time' => 'string',
            'capacity_max' => 'integer',
            'capacity_bedrooms' => 'integer',
            'capacity_beds' => 'integer',
            'capacity_bathrooms' => 'decimal:1',
            'timezone_offset' => 'string',
        ];
    }

    /**
     * The address as the public listing cards show it: street, city, state and
     * postcode on one line.
     *
     * Hospitable puts the house number at the front of address_street ("10 Luke
     * Road") and uses address_number for the unit ("2"), so the number this
     * toggle hides is stripped off the street rather than left off the front.
     * The unit number is never public.
     */
    public function publicAddressLine(): ?string
    {
        $street = trim((string) $this->address_street);

        if (! $this->show_street_number) {
            $street = $this->streetWithoutHouseNumber($street);
        }

        $parts = array_filter([
            $street,
            $this->address_city,
            $this->address_state,
            $this->address_postcode,
        ], fn ($part) => $part !== null && trim((string) $part) !== '');

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Drop a leading house number, keeping forms like "10A" and "10-12" in one
     * piece. An ordinal is a street name ("1st Avenue"), not a number, and a
     * street that is nothing but a number is left alone rather than emptied.
     */
    protected function streetWithoutHouseNumber(string $street): string
    {
        if (preg_match('/^\d+(st|nd|rd|th)\b/i', $street)) {
            return $street;
        }

        $stripped = trim(preg_replace('/^\d+[a-z]?(-\d+[a-z]?)?\s+/i', '', $street, 1));

        return $stripped === '' ? $street : $stripped;
    }

    /**
     * Get the house rules for the property.
     */
    public function houseRules(): HasOne
    {
        return $this->hasOne(PropertyHouseRule::class, 'property_id');
    }

    /**
     * Taxes on direct bookings, from Hospitable.
     */
    public function taxes(): HasMany
    {
        return $this->hasMany(PropertyTax::class, 'property_id');
    }

    /**
     * Get the property amenities (pivot).
     */
    public function propertyAmenities(): HasMany
    {
        return $this->hasMany(PropertyAmenity::class, 'property_id');
    }

    public function host()
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    /**
     * Get the amenities for the property.
     */
    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(
            Amenity::class,
            'property_amenities',
            'property_id',
            'amenity_id'
        );
    }

    /**
     * Get the images for the property.
     */
    public function images(): HasMany
    {
        return $this->hasMany(PropertyImage::class, 'property_id');
    }

    public function coverImage(): HasOne
    {
        return $this->hasOne(PropertyImage::class, 'property_id')->orderByDesc('is_primary')->orderBy('order');
    }

    /**
     * The listing's cover photo, from its own photos. picture_url is an Airbnb
     * link copied once at import, and it stops working when the photo changes
     * on Airbnb, so it is only the fallback for a listing with no photos.
     */
    public function coverPhotoUrl(): ?string
    {
        return $this->coverImage?->url ?? $this->picture_url;
    }

    /**
     * Get the reviews for the property.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(PropertyReview::class, 'property_id');
    }

    /**
     * Get the parent property.
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'parent_id');
    }

    /**
     * Get the child properties.
     */
    public function children(): HasMany
    {
        return $this->hasMany(Property::class, 'parent_id');
    }

    /**
     * The listings a stay here also closes, following Hospitable's parent and
     * child setup: a whole house and the units inside it. A stay on the house
     * closes every unit, and a stay on a unit closes the house. Units don't
     * close each other, and blocks never spread.
     *
     * @return array<int, string>
     */
    public function linkedPropertyIds(): array
    {
        $ids = static::where('parent_id', $this->id)->pluck('id')->all();

        if ($this->parent_id) {
            $ids[] = $this->parent_id;
        }

        return $ids;
    }

    /**
     * Get the room details for the property.
     */
    public function roomDetails(): HasMany
    {
        return $this->hasMany(RoomDetail::class, 'property_id');
    }

    /**
     * The staff written translations of this property's title and description,
     * one row per language.
     */
    public function translations(): HasMany
    {
        return $this->hasMany(PropertyTranslation::class, 'property_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'property_id');
    }

    public function blockedDates(): HasMany
    {
        return $this->hasMany(BlockedDate::class, 'property_id');
    }

    /**
     * The nightly prices, minimum stays and availability copied from Hospitable.
     */
    public function calendarDays(): HasMany
    {
        return $this->hasMany(CalendarDay::class, 'property_id');
    }

    /**
     * Sobi's fees, acceptance mode and payment terms. Use
     * PropertyBookingSettings::for() to get defaults when there is no row.
     */
    public function bookingSettings(): HasOne
    {
        return $this->hasOne(PropertyBookingSettings::class, 'property_id');
    }
}
