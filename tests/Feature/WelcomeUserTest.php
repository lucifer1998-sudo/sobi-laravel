<?php

namespace Tests\Feature;

use App\Mail\PasswordLinkMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WelcomeUserTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['owner', 'staff', 'user'] as $role) {
            Role::create(['name' => $role]);
        }
        $this->owner = User::factory()->create();
        $this->owner->assignRole('owner');
        Mail::fake();
    }

    /** Creates a user from the admin and returns the token from their welcome email. */
    private function createUser(array $fields = []): string
    {
        $this->actingAs($this->owner)
            ->postJson('/api/users', array_merge(['name' => 'Rita Staff', 'email' => 'rita@example.com', 'roles' => ['staff']], $fields))
            ->assertCreated();

        $token = null;
        Mail::assertQueued(PasswordLinkMail::class, function (PasswordLinkMail $mail) use (&$token) {
            $token = $mail->token;

            return $mail->hasTo('rita@example.com') && $mail->kind === PasswordLinkMail::WELCOME;
        });

        return $token;
    }

    public function test_a_user_staff_create_is_verified_and_gets_a_welcome_email_without_a_password(): void
    {
        $this->createUser();

        $rita = User::where('email', 'rita@example.com')->first();
        $this->assertNotNull($rita->email_verified_at);
        $this->assertSame(['staff'], $rita->getRoleNames()->all());

        $mail = new PasswordLinkMail($rita, 'abc', PasswordLinkMail::WELCOME);
        $mail->assertSeeInHtml('/set-password?token=abc&amp;email=rita%40example.com', false);
        $mail->assertSeeInHtml('Set your password');
    }

    public function test_the_link_sets_the_password_once(): void
    {
        $token = $this->createUser();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/set-password', [
            'token' => $token, 'email' => 'rita@example.com', 'password' => 'a-good-password', 'password_confirmation' => 'a-good-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('a-good-password', User::where('email', 'rita@example.com')->value('password')));

        // Used up.
        $this->postJson('/api/set-password', [
            'token' => $token, 'email' => 'rita@example.com', 'password' => 'another-password', 'password_confirmation' => 'another-password',
        ])->assertJsonValidationErrors('email');
    }

    public function test_the_link_lasts_a_week(): void
    {
        $token = $this->createUser();
        $this->app['auth']->forgetGuards();
        $this->travel(8)->days();

        $this->postJson('/api/set-password', [
            'token' => $token, 'email' => 'rita@example.com', 'password' => 'a-good-password', 'password_confirmation' => 'a-good-password',
        ])->assertJsonValidationErrors('email');
    }

    public function test_a_password_typed_in_by_staff_still_works(): void
    {
        $this->createUser(['password' => 'typed-by-staff', 'password_confirmation' => 'typed-by-staff']);

        $this->assertTrue(Hash::check('typed-by-staff', User::where('email', 'rita@example.com')->value('password')));
    }

    public function test_staff_can_send_a_fresh_link_which_replaces_the_old_one(): void
    {
        $oldToken = $this->createUser();
        $rita = User::where('email', 'rita@example.com')->first();
        $rita->update(['email_verified_at' => null]);
        Mail::fake();

        $this->actingAs($this->owner)->postJson("/api/users/{$rita->id}/welcome-email")->assertOk();

        $newToken = null;
        Mail::assertQueued(PasswordLinkMail::class, function (PasswordLinkMail $mail) use (&$newToken) {
            $newToken = $mail->token;

            return $mail->hasTo('rita@example.com');
        });
        $this->app['auth']->forgetGuards();

        $fields = ['email' => 'rita@example.com', 'password' => 'a-good-password', 'password_confirmation' => 'a-good-password'];
        $this->postJson('/api/set-password', ['token' => $oldToken] + $fields)->assertJsonValidationErrors('email');
        $this->postJson('/api/set-password', ['token' => $newToken] + $fields)->assertOk();
        // Using the link proves the address works.
        $this->assertNotNull($rita->fresh()->email_verified_at);
    }

    public function test_only_staff_can_resend_it(): void
    {
        $guest = User::factory()->create();
        $guest->assignRole('user');

        $this->actingAs($guest)->postJson("/api/users/{$this->owner->id}/welcome-email")->assertForbidden();
        Mail::assertNothingQueued();
    }
}
