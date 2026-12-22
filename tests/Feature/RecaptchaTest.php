<?php

namespace Tests\Feature;

use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RecaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['services.recaptcha.secret_key' => 'test-secret', 'services.recaptcha.min_score' => 0.5]);
    }

    private function googleSays(array $answer): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response($answer)]);
    }

    private function sendLead(?string $token = 'token-from-the-browser')
    {
        return $this->postJson('/api/leads', [
            'firstname' => 'Ana',
            'lastname' => 'Lopez',
            'email' => 'ana@example.com',
            'phone' => '555 0100',
            'message' => 'Hello',
            'source' => 'contact',
            'recaptcha_token' => $token,
        ]);
    }

    public function test_a_person_gets_through(): void
    {
        $this->googleSays(['success' => true, 'score' => 0.9, 'action' => 'lead']);

        $this->sendLead()->assertSuccessful();

        $this->assertSame(1, Lead::count());
        Http::assertSent(fn ($request) => $request['secret'] === 'test-secret' && $request['response'] === 'token-from-the-browser');
    }

    public function test_a_low_score_is_turned_away(): void
    {
        $this->googleSays(['success' => true, 'score' => 0.1, 'action' => 'lead']);

        $this->sendLead()->assertUnprocessable()->assertJsonValidationErrors('recaptcha_token');

        $this->assertSame(0, Lead::count());
    }

    public function test_an_expired_or_reused_token_is_turned_away(): void
    {
        $this->googleSays(['success' => false, 'error-codes' => ['timeout-or-duplicate']]);

        $this->sendLead()->assertJsonValidationErrors('recaptcha_token');
    }

    public function test_a_token_made_for_another_form_is_turned_away(): void
    {
        $this->googleSays(['success' => true, 'score' => 0.9, 'action' => 'signup']);

        $this->sendLead()->assertJsonValidationErrors('recaptcha_token');
    }

    public function test_a_missing_token_is_turned_away_without_asking_google(): void
    {
        Http::fake();

        $this->sendLead(null)->assertJsonValidationErrors('recaptcha_token');

        Http::assertNothingSent();
    }

    public function test_the_message_is_in_the_visitors_language(): void
    {
        $this->googleSays(['success' => false]);

        $this->withHeader('Accept-Language', 'es')->sendLead()
            ->assertJsonPath('errors.recaptcha_token.0', __('messages.recaptcha_failed', [], 'es'));
    }

    public function test_google_being_down_does_not_block_people(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->sendLead()->assertSuccessful();
    }

    public function test_with_no_secret_key_the_check_is_skipped(): void
    {
        config(['services.recaptcha.secret_key' => null]);
        Http::fake();

        $this->sendLead(null)->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_sign_up_and_forgot_password_are_checked(): void
    {
        $this->googleSays(['success' => true, 'score' => 0.1, 'action' => 'signup']);

        $this->postJson('/register', [
            'name' => 'Ana Lopez',
            'email' => 'ana@example.com',
            'phone' => '5550100',
            'password' => 'a-Long-password-1!',
            'password_confirmation' => 'a-Long-password-1!',
            'recaptcha_token' => 'token',
        ])->assertJsonValidationErrors('recaptcha_token');

        $this->postJson('/forgot-password', ['email' => 'ana@example.com', 'recaptcha_token' => 'token'])
            ->assertJsonValidationErrors('recaptcha_token');
    }

    public function test_the_public_rental_application_is_checked(): void
    {
        $this->googleSays(['success' => true, 'score' => 0.1, 'action' => 'application']);

        $this->postJson('/api/applications', ['first_name' => 'Ana', 'recaptcha_token' => 'token'])
            ->assertJsonValidationErrors('recaptcha_token');
    }
}
