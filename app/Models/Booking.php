<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Booking extends Model
{
    use HasFactory;

    public const SOURCE_SOBI = 'sobi';

    public const SOURCE_HOSPITABLE = 'hospitable';

    public const SOURCE_MANUAL = 'manual';

    /**
     * Created at checkout, waiting for the first payment. Holds the dates
     * only until expires_at, so an abandoned checkout frees them on its own.
     */
    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_BOOKED = 'booked';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CONFLICT = 'conflict';

    // Long stays start as applications (candidates). The dates stay open
    // until an approved candidate pays the move-in payment.
    public const STATUS_APPLIED = 'applied';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_APPROVAL_LAPSED = 'approval_lapsed';

    // Another candidate paid for these dates first.
    public const STATUS_DATES_TAKEN = 'dates_taken';

    /**
     * Candidates still in the running. They don't hold the dates.
     */
    public const CANDIDATE_STATUSES = [
        self::STATUS_APPLIED,
        self::STATUS_APPROVED,
        self::STATUS_APPROVAL_LAPSED,
    ];

    /**
     * Statuses that keep the nights off the market. Cancelled, expired and
     * conflicting bookings give their dates back.
     */
    public const HOLDING_STATUSES = [
        self::STATUS_RESERVED,
        self::STATUS_PENDING_REVIEW,
        self::STATUS_BOOKED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'reference',
        'property_id',
        'user_id',
        'created_by',
        'source',
        'hospitable_reservation_id',
        'platform',
        'platform_code',
        'hospitable_sync_status',
        'hospitable_sync_error',
        'check_in',
        'check_out',
        'adults',
        'children',
        'infants',
        'pets',
        'guest_name',
        'guest_email',
        'guest_phone',
        'guest_locale',
        'trip_reason',
        'admin_notes',
        'notify_emails',
        'status',
        'acceptance',
        'accepted_at',
        'approval_expires_at',
        'review_requested_at',
        'review_reminder_sent_at',
        'review_final_sent_at',
        'payment_hold_until',
        'verified_at',
        'expires_at',
        'cancelled_at',
        'currency',
        'subtotal',
        'fees_total',
        'discount_total',
        'tax_total',
        'total',
        'price_breakdown',
        'stay_type',
        'stripe_payment_method_id',
        'payment_method_type',
        'stripe_promotion_code_id',
        'stripe_coupon_id',
        'save_card',
        'terms_accepted_at',
        'verification_requested_at',
        'verification_submitted_at',
        'refund_due',
        'refunded_at',
        'deposit_refunded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'check_in' => DateOnly::class,
            'check_out' => DateOnly::class,
            'notify_emails' => 'array',
            'price_breakdown' => 'array',
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'approval_expires_at' => 'datetime',
            'review_requested_at' => 'datetime',
            'review_reminder_sent_at' => 'datetime',
            'review_final_sent_at' => 'datetime',
            'payment_hold_until' => 'datetime',
            'cancelled_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'verification_requested_at' => 'datetime',
            'verification_submitted_at' => 'datetime',
            'refunded_at' => 'datetime',
            'deposit_refunded_at' => 'datetime',
            'save_card' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            if (! $booking->reference) {
                $booking->reference = static::newReference();
            }
        });
    }

    /**
     * The order number guests and staff quote, e.g. SOBI-7K2QXM. It is also
     * sent to Hospitable as the reservation code, which is how a reservation
     * echoed back by Hospitable is matched to the booking that created it.
     */
    public static function newReference(): string
    {
        do {
            $reference = 'SOBI-'.Str::upper(Str::random(6));
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    public function verificationDocuments(): HasMany
    {
        return $this->hasMany(BookingVerificationDocument::class);
    }

    public function rentalApplications(): HasMany
    {
        return $this->hasMany(RentalApplication::class);
    }

    /**
     * The guest's latest rental application for this stay, if any. A guest
     * can send it again, and the newest one is what staff review.
     */
    public function latestRentalApplication(): ?RentalApplication
    {
        return $this->rentalApplications()->latest('id')->first();
    }

    /**
     * Long stays need a rental application before they can be accepted.
     */
    /**
     * Still going: holding its dates, or a long-stay candidate. The guest can
     * send their ID and rental application while it is.
     */
    public function isOpen(): bool
    {
        return in_array($this->status, self::HOLDING_STATUSES, true)
            || in_array($this->status, self::CANDIDATE_STATUSES, true);
    }

    public function isCandidate(): bool
    {
        return in_array($this->status, self::CANDIDATE_STATUSES, true);
    }

    public function needsRentalApplication(): bool
    {
        if ($this->source === self::SOURCE_HOSPITABLE) {
            return false;
        }

        return $this->check_in->diffInDays($this->check_out) >= config('booking.long_stay_nights');
    }

    /**
     * What the guest has actually paid so far, in cents.
     */
    public function amountPaid(): int
    {
        return (int) $this->payments()->where('status', Payment::STATUS_PAID)->sum('amount');
    }

    public function review(): HasOne
    {
        return $this->hasOne(PropertyReview::class);
    }

    public function conditionStatement(): HasOne
    {
        return $this->hasOne(ConditionStatement::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('sequence');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The admin who entered a manual booking.
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Bookings that still hold any night between $checkIn and $checkOut.
     * Stays touch without overlapping when one leaves the morning the next
     * one arrives, so the comparisons are strict.
     */
    public function scopeHoldingNightsBetween(Builder $query, string $checkIn, string $checkOut): Builder
    {
        return $query->where(function (Builder $statuses) {
            $statuses->whereIn('status', self::HOLDING_STATUSES)
                // A short stay being paid for. A long-stay application fee
                // being paid doesn't hold anything: candidates share the dates.
                ->orWhere(function (Builder $awaiting) {
                    $awaiting->where('status', self::STATUS_AWAITING_PAYMENT)
                        ->where('expires_at', '>', now())
                        ->where(fn (Builder $type) => $type->whereNull('stay_type')->orWhere('stay_type', '!=', 'monthly'));
                })
                // An approved candidate in the middle of paying the move-in payment.
                ->orWhere(function (Builder $paying) {
                    $paying->where('status', self::STATUS_APPROVED)
                        ->where('payment_hold_until', '>', now());
                });
        })
            ->where('check_in', '<', $checkOut)
            ->where('check_out', '>', $checkIn);
    }
}
