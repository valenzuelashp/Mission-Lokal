<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ScheduleInventoryTest extends TestCase
{
    public function test_required_background_tasks_are_registered_with_stable_names(): void
    {
        $exitCode = Artisan::call('schedule:list', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $tasks = json_decode(Artisan::output(), true);
        $this->assertIsArray($tasks);

        $descriptions = array_column($tasks, 'description');
        $this->assertContains('missions:check-unacknowledged', $descriptions);
        $this->assertContains('missions:send-acknowledgement-reminders', $descriptions);
        $this->assertContains('missions:check-overdue', $descriptions);
        $this->assertContains('civic-xp:monthly-reset', $descriptions);
    }
}
