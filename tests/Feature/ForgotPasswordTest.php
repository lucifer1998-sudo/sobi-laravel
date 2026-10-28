<?php

namespace Tests\Feature;

use App\Mail\PasswordLinkMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->user = User::factory()->create(['email' => 'ana@example.com']);
    }

    private function requestLink(string $email, string $language = 'en')
    {
        return $this->postJson('/forgot-password', ['email' => $email], ['Accept-Language' => $language]);
    }

    public function test_the_link_goes_out_in_the_language_the_person_was_reading(): void
    {
        $this->requestLink('ana@example.com', 'es')->assertOk();

        Mail::assertQueued(PasswordLinkMail::class, fn (PasswordLinkMail $mail) => $mail->hasTo('ana@example.com')
            && $mail->kind === PasswordLinkMail::RESET
            && $mail->locale === 'es');

        $mail = new PasswordLinkMail($this->user, 'abc', PasswordLinkMail::RESET);
        $mail->assertSeeInHtml('/set-password?token=abc&amp;email=ana%40example.com&amp;reset=1', false);
    }

    public function test_an_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        $known = $this->requestLink('ana@example.com')->assertOk()->json('message');
        $this->travel(2)->minutes();

        $this->requestLink('nobody@example.com')->assertOk()->assertJsonPath('message', $known);
        Mail::assertQueuedCount(1);
    }

    public function test_the_reset_link_sets_a_new_password_and_lasts_an_hour(): void
    {
        $token = Password::broker()->createToken($this->user);
        $fields = ['email' => 'ana@example.com', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'];

        $this->postJson('/reset-password', ['token' => $token] + $fields)->assertOk();
        $this->assertTrue(Hash::check('a-new-password', $this->user->fresh()->password));

        $expired = Password::broker()->createToken($this->user);
        $this->travel(61)->minutes();
        $this->postJson('/reset-password', ['token' => $expired] + $fields)->assertJsonValidationErrors('email');
    }

    public function test_reset_and_welcome_links_cannot_stand_in_for_each_other(): void
    {
        $fields = ['email' => 'ana@example.com', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'];

        $resetToken = Password::broker()->createToken($this->user);
        $this->postJson('/api/set-password', ['token' => $resetToken] + $fields)->assertJsonValidationErrors('email');

        $welcomeToken = Password::broker('welcome')->createToken($this->user);
        $this->postJson('/reset-password', ['token' => $welcomeToken] + $fields)->assertJsonValidationErrors('email');
    }
}
