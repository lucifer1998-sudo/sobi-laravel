<?php

namespace Tests\Feature;

use App\Mail\Bookings\ConditionStatementRequest;
use App\Mail\Bookings\ConditionStatementSigned;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\ConditionStatement;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ConditionStatementTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $staff;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-30 15:00'));
        config(['mail.admin_address' => 'staff@sobi.test', 'services.frontend.url' => 'https://sobirentals.com']);
        Mail::fake();
        Storage::fake('local');

        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->property = Property::factory()->create(['capacity_bedrooms' => 2, 'capacity_bathrooms' => 1.5]);
    }

    private function longStay(array $changes = []): Booking
    {
        return Booking::create(array_merge([
            'property_id' => $this->property->id, 'source' => Booking::SOURCE_SOBI, 'status' => Booking::STATUS_BOOKED,
            'check_in' => '2026-12-01', 'check_out' => '2027-02-01', 'stay_type' => 'monthly',
            'guest_name' => 'Ana Silva', 'guest_email' => 'ana@example.com', 'guest_locale' => 'en',
        ], $changes));
    }

    public function test_a_listing_checklist_is_built_from_its_rooms_and_staff_can_change_it(): void
    {
        $template = $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/condition-statement")
            ->assertOk()
            ->assertJsonPath('saved', false)
            ->json();

        $this->assertSame(
            ['living_room', 'kitchen', 'dining_room', 'bedroom_1', 'bedroom_2', 'bathroom', 'half_bath', 'other'],
            array_column($template['rooms'], 'id'),
        );
        $this->assertSame('Bedroom 2', $template['rooms'][4]['display_name']);

        // Switch the dining room off and add an item to the kitchen.
        $rooms = $template['rooms'];
        $rooms[2]['enabled'] = false;
        $rooms[1]['items'][] = ['id' => 'custom_coffee', 'name' => 'Coffee machine', 'enabled' => true];
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/condition-statement", ['rooms' => $rooms])
            ->assertOk()
            ->assertJsonPath('saved', true);

        $rooms[1]['items'][] = ['id' => 'custom_blank', 'name' => '', 'enabled' => true];
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/condition-statement", ['rooms' => $rooms])->assertStatus(422);

        // The statement copies only what's switched on.
        $this->artisan('bookings:condition-statements')->assertSuccessful();
        $booking = $this->longStay();
        $this->artisan('bookings:condition-statements')->assertSuccessful();
        $statement = $booking->conditionStatement;
        $this->assertNotContains('dining_room', array_column($statement->rooms, 'id'));
        $this->assertContains('custom_coffee', array_column($statement->rooms[1]['items'], 'id'));
    }

    public function test_every_sobi_stay_gets_it_the_day_before_check_in_once(): void
    {
        $long = $this->longStay();
        $short = $this->longStay(['check_out' => '2026-12-05', 'stay_type' => 'short', 'guest_email' => 'ben@example.com']);
        $manual = $this->longStay(['source' => Booking::SOURCE_MANUAL, 'check_out' => '2026-12-04', 'guest_email' => 'eve@example.com']);
        $later = $this->longStay(['check_in' => '2026-12-10', 'guest_email' => 'cy@example.com']);
        $notBooked = $this->longStay(['status' => Booking::STATUS_PENDING_REVIEW, 'guest_email' => 'di@example.com']);
        // Hospitable bookings are only sent by staff, even when the guest's email is known.
        $vrbo = $this->longStay(['source' => Booking::SOURCE_HOSPITABLE, 'platform' => 'homeaway', 'check_out' => '2026-12-03', 'guest_email' => 'fay@example.com']);

        $this->artisan('bookings:condition-statements')->assertSuccessful();
        $this->artisan('bookings:condition-statements')->assertSuccessful();

        Mail::assertQueued(ConditionStatementRequest::class, 3);
        Mail::assertQueued(ConditionStatementRequest::class, fn ($mail) => $mail->hasTo('ana@example.com')
            && str_starts_with($mail->formUrl, 'https://sobirentals.com/condition-statement/'));
        foreach ([$long, $short, $manual] as $booking) {
            $this->assertNotNull($booking->fresh()->conditionStatement->emailed_at);
        }
        foreach ([$later, $notBooked, $vrbo] as $booking) {
            $this->assertNull($booking->fresh()->conditionStatement);
        }
    }

    public function test_staff_send_it_for_a_hospitable_booking(): void
    {
        $vrbo = $this->longStay(['source' => Booking::SOURCE_HOSPITABLE, 'check_in' => '2026-12-20', 'check_out' => '2026-12-23', 'guest_email' => 'fay@example.com']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$vrbo->id}/condition-statement")
            ->assertOk()
            ->assertJsonPath('condition_statement.emailed_at', fn ($value) => $value !== null);
        Mail::assertQueued(ConditionStatementRequest::class, fn ($mail) => $mail->hasTo('fay@example.com'));
    }

    public function test_staff_can_make_one_for_a_guest_with_no_email_and_copy_its_link(): void
    {
        $booking = $this->longStay(['source' => Booking::SOURCE_HOSPITABLE, 'check_in' => '2026-12-20', 'check_out' => '2026-12-23', 'guest_email' => null]);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/condition-statement")
            ->assertOk()
            ->assertJsonPath('condition_statement.emailed_at', null)
            ->assertJsonPath('condition_statement.form_url', fn ($url) => str_contains($url, '/condition-statement/'));
        Mail::assertNothingQueued();
    }

    /**
     * Every item good, except the kitchen counters.
     */
    private function answers(ConditionStatement $statement, array $countersAnswer): array
    {
        $answers = [];
        foreach ($statement->rooms as $room) {
            foreach ($room['items'] as $item) {
                $answers[$room['id']][$item['id']] = ['status' => 'good'];
            }
        }
        $answers['kitchen']['counters'] = $countersAnswer;

        return $answers;
    }

    public function test_the_guest_fills_it_in_with_photos_and_signs_it(): void
    {
        $booking = $this->longStay();
        $this->artisan('bookings:condition-statements');
        $statement = $booking->conditionStatement;
        $url = "/api/condition-statements/{$statement->token}";

        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('inspection_date', '2026-12-01')
            ->assertJsonPath('instructions', fn ($text) => str_contains($text, 'three days'));

        $path = $this->post("{$url}/photos", ['room' => 'kitchen', 'item' => 'counters', 'photo' => UploadedFile::fake()->image('chip.jpg')], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('path');
        Storage::disk('local')->assertExists($path);
        $this->get("{$url}/photo?path=".urlencode($path))->assertOk();
        $this->get("{$url}/photo?path=".urlencode('bookings/other/secret.png'))->assertNotFound();

        $this->postJson("{$url}/draft", ['answers' => ['kitchen' => ['counters' => ['status' => 'damaged', 'note' => 'Chip', 'photos' => [$path, 'forged.png']]]]])->assertOk();
        $this->assertSame([$path], $statement->fresh()->answers['kitchen']['counters']['photos']);

        // A problem needs a note, and every item needs an answer.
        $this->postJson("{$url}/submit", [
            'answers' => $this->answers($statement, ['status' => 'damaged', 'photos' => [$path]]),
            'inspection_date' => '2026-12-01', 'signature' => self::SIGNATURE, 'acknowledged' => true,
        ])->assertJsonValidationErrors('answers');

        $this->postJson("{$url}/submit", [
            'answers' => $this->answers($statement, ['status' => 'damaged', 'note' => 'Chip by the sink', 'photos' => [$path]]),
            'comments' => 'All keys received.', 'inspection_date' => '2026-12-01', 'signature' => self::SIGNATURE, 'acknowledged' => true,
        ])->assertOk();

        $statement->refresh();
        $this->assertNotNull($statement->submitted_at);
        $this->assertCount(1, $statement->flagged());
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::STATEMENT_SUBMITTED);
        $this->postJson("{$url}/draft", ['answers' => []])->assertStatus(422);
    }

    public function test_staff_countersign_and_both_get_the_signed_pdf(): void
    {
        $booking = $this->longStay();
        $this->artisan('bookings:condition-statements');
        $statement = $booking->conditionStatement;
        $this->postJson("/api/condition-statements/{$statement->token}/submit", [
            'answers' => $this->answers($statement, ['status' => 'needs_attention', 'note' => 'Loose hinge']),
            'inspection_date' => '2026-12-01', 'signature' => self::SIGNATURE, 'acknowledged' => true,
        ])->assertOk();

        $this->actingAs($this->staff)->getJson("/api/a/condition-statements/{$statement->id}")
            ->assertOk()
            ->assertJsonPath('flagged.0.item', 'Countertops')
            ->assertJsonPath('flagged.0.status', 'needs_attention');

        $this->actingAs($this->staff)->postJson("/api/a/condition-statements/{$statement->id}/countersign", ['signature' => self::SIGNATURE])
            ->assertOk()
            ->assertJsonPath('signed_by', $this->staff->name);

        $statement->refresh();
        Storage::disk('local')->assertExists($statement->pdf_path);
        Mail::assertQueued(ConditionStatementSigned::class, fn ($mail) => $mail->hasTo('ana@example.com') && ! $mail->forStaff);
        Mail::assertQueued(ConditionStatementSigned::class, fn ($mail) => $mail->hasTo($this->staff->email) && $mail->forStaff);
        $this->actingAs($this->staff)->get("/api/a/condition-statements/{$statement->id}/pdf")->assertOk();
        $this->actingAs($this->staff)->postJson("/api/a/condition-statements/{$statement->id}/countersign", ['signature' => self::SIGNATURE])->assertStatus(422);
    }

    public function test_staff_send_it_early_delete_it_and_guests_are_kept_out(): void
    {
        $booking = $this->longStay(['check_in' => '2026-12-20']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/condition-statement")
            ->assertOk()
            ->assertJsonPath('condition_statement.emailed_at', fn ($value) => $value !== null);
        Mail::assertQueued(ConditionStatementRequest::class);
        $statement = $booking->fresh()->conditionStatement;

        $guest = User::factory()->create();
        $this->actingAs($guest)->getJson('/api/a/condition-statements')->assertForbidden();

        $this->actingAs($this->staff)->getJson('/api/a/condition-statements')->assertOk()->assertJsonPath('data.0.reference', $booking->reference);
        $this->actingAs($this->staff)->deleteJson("/api/a/condition-statements/{$statement->id}")->assertOk();
        $this->assertNull($booking->fresh()->conditionStatement);
    }
}
