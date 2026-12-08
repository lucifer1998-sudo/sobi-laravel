<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_CANCELLED = 'cancelled';

    // A bank debit (ACH) on its way; Stripe confirms it in a few business days.
    public const STATUS_PROCESSING = 'processing';

    // Paid by Zelle: waiting for staff to see it arrive and mark it paid.
    public const STATUS_AWAITING_ZELLE = 'awaiting_zelle';

    // A month's rent on a long stay; the only kind that gets reminders and retries.
    public const KIND_RENT = 'rent';

    // After the charge on the due date fails, it is tried again this many days
    // later: day 3 and day 5, counting the due date as day 1 (Jan 3 and Jan 5
    // for rent due on Jan 1).
    public const RENT_RETRY_DAYS = [2, 4];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'booking_id',
        'sequence',
        'kind',
        'status',
        'due_date',
        'amount',
        'discount',
        'items',
        'stripe_invoice_id',
        'stripe_payment_intent_id',
        'stripe_fee',
        'paid_at',
        'zelle_chosen_at',
        'zelle_sent_at',
        'failure_message',
        'attempts',
        'reminder_7_sent_at',
        'reminder_3_sent_at',
        'overdue_3_sent_at',
        'overdue_5_sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_date' => DateOnly::class,
            'items' => 'array',
            'amount' => 'integer',
            'discount' => 'integer',
            'stripe_fee' => 'integer',
            'paid_at' => 'datetime',
            'zelle_chosen_at' => 'datetime',
            'zelle_sent_at' => 'datetime',
            'attempts' => 'integer',
            'reminder_7_sent_at' => 'datetime',
            'reminder_3_sent_at' => 'datetime',
            'overdue_3_sent_at' => 'datetime',
            'overdue_5_sent_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
