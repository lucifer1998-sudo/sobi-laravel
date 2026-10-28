<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }

    /**
     * The saved value, or the default from config/booking.php when nobody has
     * changed it yet.
     */
    public static function get(string $key): mixed
    {
        $setting = static::where('key', $key)->first();

        if ($setting) {
            return $setting->value;
        }

        return config("booking.defaults.$key");
    }

    public static function put(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
