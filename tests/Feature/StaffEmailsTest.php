<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\StaffEmails;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StaffEmailsTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $role, string $email): void
    {
        Role::findOrCreate($role, 'web');
        User::factory()->create(['email' => $email])->assignRole($role);
    }

    public function test_every_owner_and_staff_account_gets_staff_notifications(): void
    {
        config(['mail.admin_address' => 'inbox@sobi.test']);
        $this->userWith('owner', 'cam@example.com');
        $this->userWith('staff', 'sam@example.com');
        $this->userWith('host', 'host@example.com');
        $this->userWith('user', 'guest@example.com');

        $this->assertSame(['cam@example.com', 'sam@example.com'], StaffEmails::all());
    }

    public function test_admin_email_is_the_fallback_while_there_is_no_owner_or_staff(): void
    {
        config(['mail.admin_address' => 'inbox@sobi.test']);

        $this->assertSame(['inbox@sobi.test'], StaffEmails::all());

        config(['mail.admin_address' => null]);
        $this->assertSame([], StaffEmails::all());
    }
}
