<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    private User $guest;

    private User $staff;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['owner', 'staff', 'host', 'user'] as $role) {
            Role::create(['name' => $role]);
        }

        $this->guest = User::factory()->create();
        $this->guest->assignRole('user');
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->owner = User::factory()->create();
        $this->owner->assignRole('owner');
    }

    public function test_a_guest_cannot_make_themselves_an_owner(): void
    {
        $this->actingAs($this->guest)
            ->postJson("/api/users/{$this->guest->id}", ['roles' => ['owner']])
            ->assertForbidden();

        $this->assertSame(['user'], $this->guest->fresh()->getRoleNames()->all());
    }

    public function test_a_guest_is_kept_out_of_users_roles_amenities_and_the_listing_editor(): void
    {
        $property = Property::factory()->create();

        $this->actingAs($this->guest)->getJson('/api/users')->assertForbidden();
        $this->actingAs($this->guest)->getJson("/api/users/{$this->owner->id}")->assertForbidden();
        $this->actingAs($this->guest)->deleteJson("/api/users/{$this->owner->id}")->assertForbidden();
        $this->actingAs($this->guest)->getJson('/api/roles')->assertForbidden();
        $this->actingAs($this->guest)->getJson('/api/hosts')->assertForbidden();
        $this->actingAs($this->guest)->getJson('/api/amenities')->assertForbidden();
        $this->actingAs($this->guest)->getJson('/api/a/listings/table')->assertForbidden();
        $this->actingAs($this->guest)->getJson("/api/a/listings/{$property->id}")->assertForbidden();
        $this->actingAs($this->guest)->postJson("/api/a/listings/{$property->id}/listed", ['listed' => false])->assertForbidden();

        $this->assertTrue($property->fresh()->listed);
        $this->assertNotNull($this->owner->fresh());
    }

    public function test_a_guest_still_reads_their_own_account(): void
    {
        $this->actingAs($this->guest)->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $this->guest->id)
            ->assertJsonMissingPath('two_factor_secret')
            ->assertJsonMissingPath('two_factor_recovery_codes');
    }

    public function test_staff_manage_ordinary_accounts_but_cannot_grant_roles(): void
    {
        $this->actingAs($this->staff)->getJson('/api/users')->assertOk();

        // Saving the form with the roles unchanged is fine.
        $this->actingAs($this->staff)
            ->postJson("/api/users/{$this->guest->id}", ['name' => 'Renamed Guest', 'roles' => ['user']])
            ->assertOk();
        $this->assertSame('Renamed Guest', $this->guest->fresh()->name);

        $this->actingAs($this->staff)
            ->postJson("/api/users/{$this->guest->id}", ['roles' => ['staff']])
            ->assertForbidden();
        $this->actingAs($this->staff)
            ->postJson("/api/users/{$this->staff->id}", ['roles' => ['owner']])
            ->assertForbidden();
        $this->actingAs($this->staff)
            ->postJson('/api/users', ['name' => 'New Staff', 'email' => 'new@sobi.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => ['staff']])
            ->assertForbidden();
        $this->actingAs($this->staff)
            ->postJson('/api/users', ['name' => 'New Guest', 'email' => 'guest@sobi.test', 'password' => 'password123', 'password_confirmation' => 'password123', 'roles' => ['user']])
            ->assertCreated();

        $this->assertSame(['user'], $this->guest->fresh()->getRoleNames()->all());
        $this->assertSame(['staff'], $this->staff->fresh()->getRoleNames()->all());
    }

    public function test_staff_can_create_an_account_without_a_phone_but_not_with_a_taken_one(): void
    {
        $this->guest->update(['phone' => '+1 617 555 0101']);

        $this->actingAs($this->staff)
            ->postJson('/api/users', ['name' => 'No Phone', 'email' => 'no-phone@sobi.test', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertCreated()
            ->assertJsonPath('phone', null);

        $this->actingAs($this->staff)
            ->postJson('/api/users', ['name' => 'Same Phone', 'email' => 'same-phone@sobi.test', 'phone' => '+1 617 555 0101', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        // Saving someone's own number again is not a clash.
        $this->actingAs($this->staff)
            ->postJson("/api/users/{$this->guest->id}", ['phone' => '+1 617 555 0101'])
            ->assertOk();
    }

    public function test_staff_cannot_change_or_delete_an_owner(): void
    {
        $this->actingAs($this->staff)
            ->postJson("/api/users/{$this->owner->id}", ['email' => 'taken-over@example.com'])
            ->assertForbidden();
        $this->actingAs($this->staff)->deleteJson("/api/users/{$this->owner->id}")->assertForbidden();

        $this->assertNotSame('taken-over@example.com', $this->owner->fresh()->email);
    }

    public function test_an_owner_grants_roles_but_the_last_owner_stays(): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/users/{$this->guest->id}", ['roles' => ['staff']])
            ->assertOk();
        $this->assertSame(['staff'], $this->guest->fresh()->getRoleNames()->all());

        $this->actingAs($this->owner)
            ->postJson("/api/users/{$this->owner->id}", ['roles' => ['staff']])
            ->assertStatus(422);
        $this->actingAs($this->owner)->deleteJson("/api/users/{$this->owner->id}")->assertStatus(422);
        $this->assertTrue($this->owner->fresh()->hasRole('owner'));

        $this->actingAs($this->owner)
            ->postJson("/api/users/{$this->guest->id}", ['roles' => ['made-up-role']])
            ->assertStatus(422);
    }
}
