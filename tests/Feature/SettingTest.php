<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_setting_nobody_changed_reads_the_config_default(): void
    {
        $this->assertSame(24, Setting::get('verification_hours'));
        $this->assertSame('auto', Setting::get('acceptance_mode'));
    }

    public function test_a_saved_setting_wins_over_the_default(): void
    {
        Setting::put('verification_hours', 48);
        Setting::put('notification_emails', ['owner@example.com', 'ops@example.com']);

        $this->assertSame(48, Setting::get('verification_hours'));
        $this->assertSame(['owner@example.com', 'ops@example.com'], Setting::get('notification_emails'));
    }

    public function test_property_factory_builds_a_property(): void
    {
        $property = Property::factory()->create();

        $this->assertTrue(Property::whereKey($property->id)->exists());
    }
}
