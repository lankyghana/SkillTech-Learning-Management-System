<?php

namespace Tests\Feature;

use App\Mail\EnrollmentConfirmed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Mail is queued on the database queue and worked from the scheduler, because the host has no worker. */
class QueueDrainTest extends TestCase
{
    use RefreshDatabase;

    public function test_queued_mail_waits_in_the_jobs_table_until_the_drain_command_sends_it(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);

        Mail::to('student@example.com')->queue(new EnrollmentConfirmed('Web Development', null));

        $this->assertSame(1, DB::table('jobs')->count(), 'the mail is stored, not sent in the request');
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());

        $this->assertSame(0, Artisan::call('queue:drain'));

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $this->assertSame('Enrollment Confirmed', $messages[0]->getOriginalMessage()->getSubject());
    }

    public function test_a_mail_that_cannot_be_sent_stays_queued_and_is_tried_again_later(): void
    {
        config(['queue.default' => 'database']);
        // A mail that cannot be sent: the transport refuses it.
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.timeout' => 1]);

        Mail::to('student@example.com')->queue(new EnrollmentConfirmed('Web Development', null));

        Artisan::call('queue:drain');

        // Tried once, then put back for a minute (three tries in all): still waiting, nothing lost.
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, (int) DB::table('jobs')->value('attempts'));
        $this->assertGreaterThan(time(), (int) DB::table('jobs')->value('available_at'));
    }

    public function test_the_scheduler_works_the_queue_every_minute_only_when_it_is_not_sync(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $event = collect($this->app->make(Schedule::class)->events())->first(fn ($e) => $e->description === 'queue:drain');

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);

        config(['queue.default' => 'sync']);
        $this->assertFalse($event->filtersPass($this->app), 'nothing to work while jobs run inside the request');

        config(['queue.default' => 'database']);
        $this->assertTrue($event->filtersPass($this->app));
    }
}
