<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CheckHospitableTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function tokenExpiringAt(int $timestamp): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256']).'.'.$encode(['exp' => $timestamp, 'scopes' => ['pat:read']]).'.signature';
    }

    public function test_a_token_with_plenty_of_time_left_passes_quietly(): void
    {
        config(['services.hospitable.api_key' => $this->tokenExpiringAt(now()->addDays(200)->timestamp)]);

        $this->artisan('hospitable:check-token')
            ->expectsOutputToContain('valid until')
            ->assertSuccessful();
    }

    public function test_a_token_close_to_expiry_warns(): void
    {
        config(['services.hospitable.api_key' => $this->tokenExpiringAt(now()->addDays(5)->timestamp)]);

        $this->artisan('hospitable:check-token')
            ->expectsOutputToContain('days left')
            ->assertSuccessful();
    }

    public function test_an_expired_token_fails(): void
    {
        config(['services.hospitable.api_key' => $this->tokenExpiringAt(now()->subDay()->timestamp)]);

        $this->artisan('hospitable:check-token')
            ->expectsOutputToContain('expired on')
            ->assertFailed();
    }

    public function test_a_missing_token_fails(): void
    {
        config(['services.hospitable.api_key' => null]);

        $this->artisan('hospitable:check-token')->assertFailed();
    }
}
