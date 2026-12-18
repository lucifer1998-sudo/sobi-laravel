<?php

namespace Tests\Feature;

use App\Mail\Bookings\ReviewRequest;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReviewsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $guest;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->guest = User::factory()->create(['name' => 'Ana Silva', 'email' => 'ana@example.com']);
        $this->property = Property::factory()->create(['checkout_time' => '10:00:00', 'listed' => true]);
    }

    private function stay(array $changes = []): Booking
    {
        return Booking::create(array_merge([
            'property_id' => $this->property->id, 'user_id' => $this->guest->id, 'source' => Booking::SOURCE_SOBI,
            'status' => Booking::STATUS_BOOKED, 'check_in' => '2026-11-20', 'check_out' => '2026-11-25',
            'guest_name' => 'Ana Silva', 'guest_email' => 'ana@example.com', 'guest_locale' => 'es',
        ], $changes));
    }

    private function review(array $changes = []): array
    {
        return array_merge([
            'rating' => 4,
            'categories' => ['cleanliness' => 5, 'accuracy' => 4, 'checkin' => 5, 'communication' => 5, 'location' => 3, 'value' => 4],
            'comment' => 'Lovely flat, easy check-in, a bit noisy at night.',
            'private_feedback' => 'The shower drain is slow.',
        ], $changes);
    }

    public function test_guests_are_asked_an_hour_after_check_out_then_reminded_at_24_and_72_hours(): void
    {
        $stay = $this->stay();
        $this->stay(['status' => Booking::STATUS_CANCELLED, 'guest_email' => 'ben@example.com']);
        $sent = fn (string $key) => Mail::queued(ReviewRequest::class, fn ($mail) => $mail->key === $key)->count();

        $this->travelTo(Carbon::parse('2026-11-25 10:30')); // half an hour after a 10:00 check-out
        $this->artisan('bookings:review-requests')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travelTo(Carbon::parse('2026-11-25 11:05'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->assertSame(1, $sent('review_request'));
        Mail::assertQueued(ReviewRequest::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->locale === 'es');
        $this->assertNotNull($stay->fresh()->review_requested_at);

        $this->travelTo(Carbon::parse('2026-11-26 10:05'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->assertSame(1, $sent('review_reminder'));
        $this->assertStringContainsString('recordamos', Mail::queued(ReviewRequest::class, fn ($mail) => $mail->key === 'review_reminder')->first()->locale('es')->render());

        $this->travelTo(Carbon::parse('2026-11-28 10:05'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->assertSame(1, $sent('review_final'));
        Mail::assertQueued(ReviewRequest::class, 3);
    }

    public function test_reminders_stop_once_the_guest_reviews_and_a_late_start_sends_the_request_first(): void
    {
        $stay = $this->stay();
        $sent = fn (string $key, string $email) => Mail::queued(ReviewRequest::class, fn ($mail) => $mail->key === $key && $mail->hasTo($email))->count();

        $this->travelTo(Carbon::parse('2026-11-25 11:05'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())->assertCreated();

        // A stay entered late, so nothing went at the hour.
        $late = $this->stay(['guest_email' => 'ben@example.com']);

        $this->travelTo(Carbon::parse('2026-11-26 12:00'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->assertSame(0, $sent('review_reminder', 'ana@example.com'));
        // Both the request and the reminder are due: the request goes, and the reminder counts as sent.
        $this->assertSame(1, $sent('review_request', 'ben@example.com'));
        $this->assertSame(0, $sent('review_reminder', 'ben@example.com'));
        $this->assertNotNull($late->fresh()->review_reminder_sent_at);

        $this->travelTo(Carbon::parse('2026-11-28 10:05'));
        $this->artisan('bookings:review-requests')->assertSuccessful();
        $this->assertSame(0, $sent('review_final', 'ana@example.com'));
        $this->assertSame(1, $sent('review_final', 'ben@example.com'));
    }

    public function test_a_guest_reviews_their_stay_once_within_14_days_and_it_shows_on_the_listing(): void
    {
        $stay = $this->stay();

        $this->travelTo(Carbon::parse('2026-11-25 09:00')); // still before check-out
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())->assertJsonValidationErrors('review');

        $this->travelTo(Carbon::parse('2026-11-27 12:00'));
        $this->actingAs($this->guest)->getJson("/api/me/bookings/{$stay->reference}")->assertJsonPath('can_review', true);
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review(['categories' => ['cleanliness' => 5]]))
            ->assertJsonValidationErrors('categories.accuracy');
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())
            ->assertCreated()
            ->assertJsonPath('reviewer_name', 'Ana')
            ->assertJsonPath('categories.location', 3);

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())->assertJsonValidationErrors('review');

        $listing = $this->getJson("/api/properties/{$this->property->id}")->assertOk();
        $listing->assertJsonPath('reviews.0.platform', 'sobi')
            ->assertJsonPath('reviews.0.comment', 'Lovely flat, easy check-in, a bit noisy at night.')
            ->assertJsonMissingPath('reviews.0.private_feedback');
        $this->assertSame(4, (int) $listing->json('reviews_summary.average_rating'));
    }

    public function test_a_short_review_is_fine_and_staff_hear_about_it(): void
    {
        config(['mail.admin_address' => 'staff@sobi.test']);
        $stay = $this->stay();
        $this->travelTo(Carbon::parse('2026-11-27 12:00'));

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review(['comment' => 'All good']))->assertCreated();

        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->hasTo($this->staff->email)
            && $mail->kind === StaffBookingAlert::REVIEW_POSTED
            && $mail->review->private_feedback === 'The shower drain is slow.');
    }

    public function test_signed_out_api_requests_get_a_401_not_a_redirect(): void
    {
        $this->get('/api/a/condition-statements/1/pdf')->assertUnauthorized();
    }

    public function test_reviews_close_14_days_after_check_out(): void
    {
        $stay = $this->stay();
        $this->travelTo(Carbon::parse('2026-12-10 09:00'));

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())->assertJsonValidationErrors('review');
    }

    public function test_staff_edit_reply_to_and_delete_sobi_reviews_only(): void
    {
        $stay = $this->stay();
        $this->travelTo(Carbon::parse('2026-11-27 12:00'));
        $id = $this->actingAs($this->guest)->postJson("/api/me/bookings/{$stay->reference}/review", $this->review())->json('id');

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/reviews")
            ->assertJsonPath('data.0.private_feedback', 'The shower drain is slow.');

        $this->actingAs($this->staff)->postJson("/api/a/reviews/{$id}", $this->review(['rating' => 5, 'comment' => 'Lovely flat, easy check-in.']))
            ->assertOk()->assertJsonPath('rating', 5);
        $this->actingAs($this->staff)->postJson("/api/a/reviews/{$id}/reply", ['text' => 'Thanks Ana, come back soon!'])
            ->assertOk()->assertJsonPath('reply', 'Thanks Ana, come back soon!');
        $this->getJson("/api/properties/{$this->property->id}")->assertJsonPath('reviews.0.responses.0.text', 'Thanks Ana, come back soon!');

        $this->actingAs($this->guest)->deleteJson("/api/a/reviews/{$id}")->assertForbidden();
        $this->actingAs($this->staff)->deleteJson("/api/a/reviews/{$id}")->assertOk();
        $this->assertNull(PropertyReview::withTrashed()->find($id));
    }

    public function test_hospitable_reviews_are_listed_read_only_and_stay_deleted_after_a_sync(): void
    {
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        Http::fake(['hospitable.test/*' => Http::response(['data' => [
            ['id' => 'rev-1', 'platform' => 'airbnb', 'reviewed_at' => '2026-10-02T10:00:00Z', 'public' => ['rating' => 5, 'review' => 'Great place']],
            ['id' => 'rev-2', 'platform' => 'vrbo', 'reviewed_at' => '2026-10-01T10:00:00Z', 'public' => ['rating' => 4, 'review' => 'Good']],
        ], 'meta' => ['current_page' => 1, 'last_page' => 1]])]);

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/reviews/sync")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.platform', 'airbnb');

        $this->actingAs($this->staff)->postJson('/api/a/reviews/rev-1', $this->review())->assertStatus(422);
        $this->actingAs($this->staff)->postJson('/api/a/reviews/rev-1/reply', ['text' => 'Thanks'])->assertStatus(422);
        $this->actingAs($this->staff)->deleteJson('/api/a/reviews/rev-1')->assertOk();

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/reviews/sync")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'rev-2');
        $this->getJson("/api/properties/{$this->property->id}")->assertJsonCount(1, 'reviews');
    }

    public function test_staff_see_reviews_ten_at_a_time(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            PropertyReview::create([
                'id' => "rev-{$i}", 'property_id' => $this->property->id, 'platform' => 'airbnb', 'rating' => 5,
                'comment' => "Review {$i}", 'reviewed_at' => Carbon::parse('2026-10-01')->addDays($i),
            ]);
        }

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/reviews")
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.id', 'rev-12');
        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/reviews?page=2")
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.id', 'rev-1');
    }

    public function test_a_sync_hospitable_cannot_answer_says_so(): void
    {
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        Http::fake(['hospitable.test/*' => Http::response([], 500)]);

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/reviews/sync")->assertStatus(502);
    }
}
