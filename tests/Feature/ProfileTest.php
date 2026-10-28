<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Property;
use App\Models\User;
use App\Services\StripeBilling;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('public');
        $this->user = User::factory()->create(['name' => 'Ana Silva', 'email' => 'ana@example.com', 'phone' => '+1 617 555 0100']);
    }

    public function test_a_user_updates_their_name_phone_and_photo(): void
    {
        $this->actingAs($this->user)
            ->post('/api/me/profile', [
                'name' => 'Ana Maria Silva',
                'email' => 'ana@example.com',
                'phone' => '+1 617 555 0199',
                'avatar' => UploadedFile::fake()->image('me.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Ana Maria Silva')
            ->assertJsonPath('email_changed', false);

        $user = $this->user->fresh();
        $this->assertSame('+1 617 555 0199', $user->phone);
        $this->assertNotNull($user->email_verified_at);
        $this->assertStringContainsString('/storage/users/avatars/', $user->avatar_url);
        Notification::assertNothingSent();
    }

    public function test_a_new_email_has_to_be_verified_again(): void
    {
        $this->actingAs($this->user)
            ->postJson('/api/me/profile', ['name' => 'Ana Silva', 'email' => 'ana.new@example.com', 'phone' => '+1 617 555 0100'])
            ->assertOk()
            ->assertJsonPath('email_changed', true);

        $this->assertNull($this->user->fresh()->email_verified_at);
        Notification::assertSentTo($this->user->fresh(), VerifyEmail::class);
    }

    public function test_someone_elses_email_or_phone_is_refused(): void
    {
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '+1 617 555 0777']);

        $this->actingAs($this->user)
            ->postJson('/api/me/profile', ['name' => 'Ana Silva', 'email' => 'taken@example.com', 'phone' => '+1 617 555 0777'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'phone']);

        $this->assertSame('ana@example.com', $this->user->fresh()->email);
    }

    public function test_the_photo_can_be_removed(): void
    {
        $this->user->forceFill(['avatar_url' => '/storage/users/avatars/old.jpg'])->save();

        $this->actingAs($this->user)
            ->postJson('/api/me/profile', ['name' => 'Ana Silva', 'email' => 'ana@example.com', 'remove_avatar' => true])
            ->assertOk();

        $this->assertNull($this->user->fresh()->avatar_url);
    }

    public function test_the_password_changes_only_with_the_current_one(): void
    {
        $this->user->forceFill(['password' => Hash::make('old-password-1')])->save();

        $this->actingAs($this->user)
            ->putJson('/user/password', ['current_password' => 'wrong', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->putJson('/user/password', ['current_password' => 'old-password-1', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertOk();

        $this->assertTrue(Hash::check('new-password-1', $this->user->fresh()->password));
    }

    public function test_saved_cards_say_which_one_upcoming_payments_use(): void
    {
        $this->app->instance(StripeBilling::class, new class extends StripeBilling
        {
            public function cards(User $user): array
            {
                return [
                    ['id' => 'pm_in_use', 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030],
                    ['id' => 'pm_spare', 'brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 1, 'exp_year' => 2031],
                ];
            }
        });
        $booking = Booking::create([
            'property_id' => Property::factory()->create()->id,
            'user_id' => $this->user->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => now()->addMonth()->toDateString(),
            'check_out' => now()->addMonths(3)->toDateString(),
            'status' => Booking::STATUS_BOOKED,
            'stripe_payment_method_id' => 'pm_in_use',
        ]);
        $booking->payments()->create(['sequence' => 2, 'kind' => 'installment', 'status' => 'scheduled', 'amount' => 50000, 'due_date' => now()->addMonth()->toDateString()]);

        $this->actingAs($this->user)->getJson('/api/me/payment-methods')
            ->assertOk()
            ->assertJsonPath('0.in_use', true)
            ->assertJsonPath('1.in_use', false);
    }

    public function test_signing_in_is_needed(): void
    {
        $this->postJson('/api/me/profile', ['name' => 'Someone'])->assertUnauthorized();
    }
}
