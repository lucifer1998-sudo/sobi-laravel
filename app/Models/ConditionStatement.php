<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One long-stay booking's condition statement: the guest goes through the
 * listing's checklist room by room, signs it, and staff countersign it.
 */
class ConditionStatement extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'booking_id',
        'token',
        'rooms',
        'instructions',
        'acknowledgment',
        'answers',
        'comments',
        'inspection_date',
        'guest_signature_path',
        'staff_signature_path',
        'signed_by',
        'pdf_path',
        'emailed_at',
        'submitted_at',
        'signed_at',
    ];

    protected $hidden = ['guest_signature_path', 'staff_signature_path', 'pdf_path'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rooms' => 'array',
            'answers' => 'array',
            'inspection_date' => 'date',
            'emailed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'signed_at' => 'datetime',
        ];
    }

    /**
     * Items the guest marked as needing attention or damaged, with their room.
     *
     * @return array<int, array{room: array, item: array, answer: array}>
     */
    public function flagged(): array
    {
        $flagged = [];
        foreach ($this->rooms as $room) {
            foreach ($room['items'] as $item) {
                $answer = $this->answers[$room['id']][$item['id']] ?? null;
                if ($answer && ($answer['status'] ?? 'good') !== 'good') {
                    $flagged[] = ['room' => $room, 'item' => $item, 'answer' => $answer];
                }
            }
        }

        return $flagged;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }
}
