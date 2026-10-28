<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'source',
        'event_id',
        'action',
        'triggers',
        'payload',
        'signature_checked',
        'processed_at',
        'error',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'triggers' => 'array',
            'payload' => 'array',
            'signature_checked' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }
}
