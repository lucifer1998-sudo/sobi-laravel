<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A listing's condition statement checklist. Until staff save one, it is
 * built from the listing's bedrooms and bathrooms (see for()).
 */
class ConditionStatementTemplate extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = ['property_id', 'rooms', 'instructions', 'acknowledgment'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['rooms' => 'array'];
    }

    public static function for(Property $property): self
    {
        return static::where('property_id', $property->id)->first()
            ?? new static(['property_id' => $property->id, 'rooms' => self::defaultRooms($property)]);
    }

    /**
     * The common rooms, a bedroom per bedroom and a bathroom per full
     * bathroom, plus a half bath when the bathroom count has one (e.g. 1.5).
     */
    public static function defaultRooms(Property $property): array
    {
        $bedrooms = max(1, (int) $property->capacity_bedrooms);
        $bathrooms = (float) ($property->capacity_bathrooms ?: 1);
        $fullBathrooms = max(1, (int) floor($bathrooms));

        $rooms = [self::room('living_room'), self::room('kitchen'), self::room('dining_room')];
        for ($number = 1; $number <= $bedrooms; $number++) {
            $rooms[] = self::room('bedroom', $bedrooms > 1 ? $number : null);
        }
        for ($number = 1; $number <= $fullBathrooms; $number++) {
            $rooms[] = self::room('bathroom', $fullBathrooms > 1 ? $number : null);
        }
        if ($bathrooms - floor($bathrooms) >= 0.5) {
            $rooms[] = self::room('half_bath');
        }
        $rooms[] = self::room('other');

        return $rooms;
    }

    private static function room(string $type, ?int $number = null): array
    {
        return [
            'id' => $number ? "{$type}_{$number}" : $type,
            'type' => $type,
            'number' => $number,
            'name' => null,
            'enabled' => true,
            'items' => array_map(
                fn (string $item) => ['id' => $item, 'name' => null, 'enabled' => true],
                config("condition_statement.room_types.{$type}.items"),
            ),
        ];
    }

    /**
     * A room's English name, for staff and the PDF: its own name, or its
     * type with a number ("Bedroom 2").
     */
    public static function roomName(array $room): string
    {
        if (! empty($room['name'])) {
            return $room['name'];
        }

        $name = config("condition_statement.room_types.{$room['type']}.name", 'Room');

        return $room['number'] ? "{$name} {$room['number']}" : $name;
    }

    public static function itemName(array $item): string
    {
        return $item['name'] ?: config("condition_statement.items.{$item['id']}", $item['id']);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
