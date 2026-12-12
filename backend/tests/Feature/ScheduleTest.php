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

    /** @return list<\Illuminate\Console\Scheduling\Event> */
    private function events(): array
    {
        // routes/console.php, where the tasks are registered, is loaded by the console kernel.
        $this->app->make(Kernel::class)->bootstrap();

        return $this->app->make(Schedule::class)->events();
    }
}
