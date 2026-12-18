<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    private const TASKS = [
        'installments:detect-overdue' => '5 0 * * *',
        'restrictions:release-satisfied' => '0 * * * *',
        'payments:send-reminders' => '0 7 * * *',
        'announcements:deliver' => '*/5 * * * *',
        'quizzes:finalize-expired' => '* * * * *',
        'queue:drain' => '* * * * *',
    ];

    public function test_every_task_runs_inside_the_scheduler_process(): void
    {
        $times = [];

        foreach ($this->events() as $event) {
            // Anything else starts a process with proc_open, which the production host disables.
            $this->assertInstanceOf(CallbackEvent::class, $event, "{$event->description} must be scheduled with call().");
            $times[$event->description] = $event->expression;
        }

        $this->assertEquals(self::TASKS, $times);
    }

    public function test_each_task_runs_its_command_and_reports_failure(): void
    {
        foreach ($this->events() as $event) {
            foreach ([0, 1] as $exitCode) {
                Artisan::shouldReceive('call')->once()->with($event->description)->andReturn($exitCode);

                $event->run($this->app);

                $this->assertSame($exitCode, $event->exitCode, $event->description);
            }
        }
    }

    public function test_a_task_still_running_is_not_started_again(): void
    {
        foreach ($this->events() as $event) {
            $this->assertTrue($event->withoutOverlapping, "{$event->description} must use withoutOverlapping().");

            // The first run takes the lock, so a second one while it holds it is skipped.
            $this->assertFalse($event->shouldSkipDueToOverlapping(), $event->description);
            $this->assertTrue($event->shouldSkipDueToOverlapping(), "{$event->description} started twice.");

            // Once released, the next run goes ahead.
            $event->mutex->forget($event);
            $this->assertFalse($event->shouldSkipDueToOverlapping(), $event->description);
            $event->mutex->forget($event);
        }
    }

    /** @return list<\Illuminate\Console\Scheduling\Event> */
    private function events(): array
    {
        // routes/console.php, where the tasks are registered, is loaded by the console kernel.
        $this->app->make(Kernel::class)->bootstrap();

        return $this->app->make(Schedule::class)->events();
    }
}
