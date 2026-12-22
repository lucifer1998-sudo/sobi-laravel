<?php

namespace Tests\Feature;

use App\Models\BlockedDate;
use App\Models\Property;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QueueNowTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
            'services.hospitable.writes_enabled' => true,
            'services.hospitable.write_property_ids' => ['*'],
        ]);

        $this->property = Property::factory()->create();
        Role::create(['name' => 'staff']);
        $this->actingAs(User::factory()->create()->assignRole('staff'));
    }

    private function blockTwoNights()
    {
        return $this->postJson("/api/a/listings/{$this->property->id}/blocked-dates", [
            'first_night' => today()->addDays(5)->toDateString(),
            'last_night' => today()->addDays(6)->toDateString(),
            'reason' => 'maintenance',
        ])->assertCreated();
    }

    public function test_the_change_is_sent_without_waiting_for_cron_but_after_the_answer(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);

        // The answer was already on its way when Hospitable was called.
        $this->blockTwoNights()->assertJsonPath('hospitable_sync_status', 'pending');

        $this->assertSame('synced', BlockedDate::firstOrFail()->hospitable_sync_status);
        Http::assertSentCount(1);
        // Only the calendar read-back is left, a minute from now.
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertGreaterThan(now()->addSeconds(30)->timestamp, DB::table('jobs')->value('available_at'));
    }

    public function test_when_hospitable_is_down_the_job_stays_queued_for_another_try(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Unavailable'], 503)]);

        $this->blockTwoNights();

        $this->assertSame('failed', BlockedDate::firstOrFail()->hospitable_sync_status);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertEquals(1, DB::table('jobs')->value('attempts'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_no_stuck_lock_can_hold_a_scheduled_task_back_for_long(): void
    {
        foreach (app(Schedule::class)->events() as $event) {
            if (! $event->withoutOverlapping) {
                continue;
            }

            $limit = str_contains((string) $event->command, 'queue:work') ? 5 : 60;
            $this->assertSame($limit, $event->expiresAt, $event->command);
        }
    }
}
