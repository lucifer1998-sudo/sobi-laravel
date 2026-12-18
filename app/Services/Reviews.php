<?php

namespace App\Services;

use App\Mail\Bookings\ReviewRequest;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\PropertyReview;
use App\Models\User;
use App\Support\StaffEmails;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reviews of stays booked through Sobi, shaped like the Airbnb ones Hospitable
 * syncs (an overall rating, six categories, a public comment and a private
 * note for the host), so the listing page shows and averages them together.
 *
 * The guest is asked an hour after check-out, reminded at 24 hours and once
 * more at 72 hours, and can review from My Bookings for 14 days after
 * check-out. Reviews are published straight away; staff
 * can edit, delete and reply to them.
 */
class Reviews
{
    public const PLATFORM = 'sobi';

    public const CATEGORIES = ['cleanliness', 'accuracy', 'checkin', 'communication', 'location', 'value'];

    public const WINDOW_DAYS = 14;

    /**
     * The review emails, by hours after the check-out time: the request, a
     * reminder and a last reminder. Each is its own editable email (Settings,
     * Emails), and the column records when it went.
     */
    public const EMAILS = [
        ['hours' => 1, 'key' => 'review_request', 'column' => 'review_requested_at'],
        ['hours' => 24, 'key' => 'review_reminder', 'column' => 'review_reminder_sent_at'],
        ['hours' => 72, 'key' => 'review_final', 'column' => 'review_final_sent_at'],
    ];

    /**
     * Sends the review emails that are due. Runs hourly from the scheduler,
     * and stops for a stay once it's reviewed.
     *
     * A guest gets one email per run at most. When more than one is due (the
     * scheduler was down, or a stay was entered late) only the latest goes,
     * and the earlier ones are counted as sent, except that the first email a
     * guest gets is always the request rather than a reminder.
     */
    public function sendRequests(): int
    {
        $bookings = Booking::with('property')
            ->where('source', Booking::SOURCE_SOBI)
            ->where('status', Booking::STATUS_BOOKED)
            ->whereNull('review_final_sent_at')
            ->whereBetween('check_out', [today()->subDays(self::WINDOW_DAYS)->toDateString(), today()->toDateString()])
            ->whereDoesntHave('review')
            ->get();

        $sent = 0;
        foreach ($bookings as $booking) {
            $hoursSinceCheckout = $this->checkedOutAt($booking)->diffInHours(now(), false);
            $due = array_values(array_filter(self::EMAILS, fn (array $email) => $hoursSinceCheckout >= $email['hours'] && ! $booking->{$email['column']}));
            if (! $due) {
                continue;
            }

            $email = $booking->review_requested_at ? end($due) : self::EMAILS[0];
            $booking->update(array_fill_keys(array_column($due, 'column'), now()));
            $sent++;

            if (! $booking->guest_email) {
                continue;
            }
            try {
                Mail::to($booking->guest_email)->locale($booking->guest_locale ?: 'en')->queue(new ReviewRequest($booking, $email['key']));
            } catch (\Throwable $e) {
                Log::error('Could not send a review email', ['booking' => $booking->reference, 'email' => $email['key'], 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    /**
     * Whether the guest can review this stay now: it was booked through Sobi,
     * they've checked out, it's within 14 days, and they haven't yet.
     */
    public function canReview(Booking $booking): bool
    {
        return $booking->source === Booking::SOURCE_SOBI
            && $booking->status === Booking::STATUS_BOOKED
            && $this->checkedOutAt($booking)->lte(now())
            && $booking->check_out->copy()->addDays(self::WINDOW_DAYS)->endOfDay()->gte(now())
            && ! $booking->review()->exists();
    }

    public function create(Booking $booking, User $user, array $data): PropertyReview
    {
        if (! $this->canReview($booking)) {
            throw ValidationException::withMessages(['review' => [__('messages.review.closed')]]);
        }

        // Airbnb shows the guest's first name only.
        $firstName = Str::before(trim((string) ($user->name ?: $booking->guest_name)), ' ');

        $review = PropertyReview::create([
            'id' => (string) Str::uuid(),
            'property_id' => $booking->property_id,
            'booking_id' => $booking->id,
            'user_id' => $user->id,
            'reviewer_name' => $firstName,
            'reviewer_avatar' => $user->avatar_url,
            'platform' => self::PLATFORM,
            'language' => $booking->guest_locale ?: 'en',
            'reviewed_at' => now(),
            'can_respond' => true,
        ] + $this->fields($data));

        $this->tellStaff($booking, $review);

        return $review;
    }

    private function tellStaff(Booking $booking, PropertyReview $review): void
    {
        $staffEmails = StaffEmails::all();
        if ($staffEmails === []) {
            return;
        }

        try {
            Mail::to($staffEmails)->queue(new StaffBookingAlert($booking->loadMissing('property'), StaffBookingAlert::REVIEW_POSTED, review: $review));
        } catch (\Throwable $e) {
            Log::error('Could not email staff about a review', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }

    public function update(PropertyReview $review, array $data): PropertyReview
    {
        $this->ensureSobi($review);
        $review->update($this->fields($data));

        return $review->fresh();
    }

    /**
     * The host's public reply, shown under the review. A blank reply removes it.
     */
    public function reply(PropertyReview $review, ?string $text): PropertyReview
    {
        $this->ensureSobi($review);
        $text = trim((string) $text);

        $review->update([
            'responses' => $text === '' ? null : [['text' => $text, 'responded_at' => now()->toIso8601String()]],
            'responded_at' => $text === '' ? null : now(),
        ]);

        return $review->fresh();
    }

    /**
     * A Sobi review is removed for good, so the guest could write it again.
     * One from Hospitable is only marked deleted, so the next sync doesn't
     * bring it back.
     */
    public function delete(PropertyReview $review): void
    {
        if ($review->platform === self::PLATFORM) {
            $review->forceDelete();
        } else {
            $review->delete();
        }
    }

    /**
     * The validated form, as stored: detailed ratings in Hospitable's shape.
     */
    private function fields(array $data): array
    {
        $detailed = [];
        foreach (self::CATEGORIES as $category) {
            $detailed[] = ['type' => $category, 'rating' => (int) $data['categories'][$category], 'comment' => null];
        }

        return [
            'rating' => (int) $data['rating'],
            'rating_platform_original' => (int) $data['rating'],
            'detailed_ratings' => $detailed,
            'comment' => trim((string) $data['comment']),
            'private_feedback' => trim((string) ($data['private_feedback'] ?? '')) ?: null,
        ];
    }

    /**
     * When the guest left: check-out day at the listing's check-out time.
     */
    private function checkedOutAt(Booking $booking): Carbon
    {
        $time = $booking->property?->checkout_time ? substr((string) $booking->property->checkout_time, 0, 5) : '11:00';

        return Carbon::parse($booking->check_out->toDateString().' '.$time);
    }

    private function ensureSobi(PropertyReview $review): void
    {
        if ($review->platform !== self::PLATFORM) {
            abort(422, 'Reviews from Hospitable can\'t be changed here, only deleted.');
        }
    }

    /**
     * Validation rules for the review form, shared by guests and staff.
     */
    public static function rules(): array
    {
        $rules = [
            'rating' => 'required|integer|min:1|max:5',
            'categories' => 'required|array',
            'comment' => 'required|string|max:2000',
            'private_feedback' => 'nullable|string|max:2000',
        ];
        foreach (self::CATEGORIES as $category) {
            $rules["categories.{$category}"] = 'required|integer|min:1|max:5';
        }

        return $rules;
    }
}
