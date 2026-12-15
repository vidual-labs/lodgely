<?php

namespace Tests\Feature;

use App\Domain\Reporting\Enums\ReportEmailCadence;
use App\Domain\Reporting\Enums\ReportEmailSendStatus;
use App\Domain\Reporting\Services\ClientViewDataBuilder;
use App\Domain\Reporting\Services\ReportEmailComposer;
use App\Domain\Reporting\Services\ReportEmailDispatcher;
use App\Domain\Reporting\Services\ReportEmailScheduleRunner;
use App\Jobs\SendClientReportEmail;
use App\Mail\ClientReportEmailMessage;
use App\Models\ClientReportEmail;
use App\Models\ClientReportEmailSchedule;
use App\Models\ClientReportEmailSend;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/**
 * Report emails: a retry must not re-mail recipients who already got the
 * report, the mailed period is the one stored on the send, the period does
 * not lose a month on the 29th-31st, schedule times survive a non-UTC
 * APP_TIMEZONE, and one failing schedule does not stop the others.
 */
class ReportEmailDeliveryFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $op;

    protected function setUp(): void
    {
        parent::setUp();
        Tenant::firstOrCreate(['id' => Tenant::DEFAULT_ID], ['slug' => 'default', 'name' => 'lodgely']);
        $this->op = $this->user('op@example.com', 'operator');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $email, string $role = 'client'): User
    {
        return User::create([
            'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('p'),
            'role' => $role, 'is_active' => true,
        ]);
    }

    private function template(array $recipients, int $months = 1): ClientReportEmail
    {
        $email = ClientReportEmail::create([
            'tenant_id' => Tenant::DEFAULT_ID,
            'name' => 'Monthly',
            'include_kpi_strip' => false,
            'include_metrics_table' => false,
            'include_ai_summary' => false,
            'period_months' => $months,
            'subject_template' => 'Your {{period}} report',
            'is_active' => true,
            'created_by' => $this->op->id,
        ]);
        $email->recipients()->sync(array_map(fn (User $u) => $u->id, $recipients));

        return $email;
    }

    private function send(ClientReportEmail $email, array $recipients, string $from = '2026-11-01', string $to = '2026-11-30'): ClientReportEmailSend
    {
        return ClientReportEmailSend::create([
            'tenant_id' => Tenant::DEFAULT_ID,
            'client_report_email_id' => $email->id,
            'period_from' => $from,
            'period_to' => $to,
            'recipient_user_ids' => array_map(fn (User $u) => $u->id, $recipients),
            'status' => ReportEmailSendStatus::Queued->value,
        ]);
    }

    public function test_a_retry_only_mails_recipients_who_did_not_get_the_report_yet(): void
    {
        Mail::fake();
        $a = $this->user('a@example.com');
        $b = $this->user('b@example.com');
        $email = $this->template([$a, $b]);
        $send = $this->send($email, [$a, $b]);

        // First attempt: composing for B blows up after A was already mailed.
        $failing = new class(app(ClientViewDataBuilder::class), $b->id) extends ReportEmailComposer
        {
            public function __construct(ClientViewDataBuilder $builder, private int $failFor)
            {
                parent::__construct($builder);
            }

            public function compose(ClientReportEmail $email, User $recipient, $from = null, $to = null): array
            {
                if ((int) $recipient->id === $this->failFor) {
                    throw new RuntimeException('compose failed');
                }

                return parent::compose($email, $recipient, $from, $to);
            }
        };

        try {
            (new SendClientReportEmail($send->id))->handle($failing);
            $this->fail('Expected the first attempt to throw');
        } catch (RuntimeException) {
        }

        $send->refresh();
        $this->assertSame(ReportEmailSendStatus::Failed, $send->status);
        $this->assertSame([$a->id], $send->mailed_user_ids);

        // The queue retries: A must not get a second copy.
        (new SendClientReportEmail($send->id))->handle(app(ReportEmailComposer::class));

        Mail::assertQueued(ClientReportEmailMessage::class, fn ($m) => $m->hasTo('a@example.com'));
        Mail::assertQueued(ClientReportEmailMessage::class, fn ($m) => $m->hasTo('b@example.com'));
        Mail::assertQueuedCount(2);

        $send->refresh();
        $this->assertSame(ReportEmailSendStatus::Sent, $send->status);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $send->mailed_user_ids);
    }

    public function test_the_job_mails_the_period_stored_on_the_send(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00'));
        $a = $this->user('a@example.com');
        $send = $this->send($this->template([$a]), [$a], '2026-11-01', '2026-11-30');

        (new SendClientReportEmail($send->id))->handle(app(ReportEmailComposer::class));

        Mail::assertQueued(ClientReportEmailMessage::class, function (ClientReportEmailMessage $m) {
            return $m->composed['period']['from'] === '2026-11-01'
                && $m->composed['period']['to'] === '2026-11-30'
                && $m->composed['period']['label'] === 'November 2026';
        });
    }

    public function test_period_does_not_lose_a_month_at_the_end_of_a_month(): void
    {
        $email = $this->template([], months: 2);

        [$from, $to] = ReportEmailComposer::periodFor($email, Carbon::parse('2026-12-31 12:00:00'));
        $this->assertSame('2026-11-01', $from->format('Y-m-d'));
        $this->assertSame('2026-12-31', $to->format('Y-m-d'));

        [$from] = ReportEmailComposer::periodFor($email, Carbon::parse('2027-03-30 12:00:00'));
        $this->assertSame('2027-02-01', $from->format('Y-m-d'));
    }

    public function test_dispatcher_stores_the_end_of_month_period_correctly(): void
    {
        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-31 08:00:00'));
        $a = $this->user('a@example.com');

        $send = app(ReportEmailDispatcher::class)->dispatchNow($this->template([$a], months: 2), $this->op);

        $this->assertSame('2026-11-01', $send->period_from->format('Y-m-d'));
        $this->assertSame('2026-12-31', $send->period_to->format('Y-m-d'));
    }

    public function test_schedule_time_survives_a_non_utc_app_timezone(): void
    {
        config()->set('app.timezone', 'Europe/Berlin');
        date_default_timezone_set('Europe/Berlin');

        try {
            Carbon::setTestNow(Carbon::parse('2026-05-18 21:00:00', 'UTC'));
            $email = $this->template([]);
            $schedule = ClientReportEmailSchedule::create([
                'client_report_email_id' => $email->id,
                'cadence'     => ReportEmailCadence::Weekly->value,
                'day_of_week' => 1,
                'hour'        => 9,
                'timezone'    => 'Europe/Berlin',
                'is_active'   => true,
            ]);

            $schedule->next_run_at = app(ReportEmailScheduleRunner::class)->computeNextRunAt($schedule);
            $schedule->save();

            // Monday 09:00 Berlin = 07:00 UTC, after a round-trip through the DB.
            $this->assertSame(
                '2026-05-25 07:00:00',
                $schedule->fresh()->next_run_at->copy()->setTimezone('UTC')->format('Y-m-d H:i:s'),
            );
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_one_failing_schedule_does_not_stop_the_others(): void
    {
        Bus::fake();
        Carbon::setTestNow(Carbon::parse('2026-05-18 12:00:00'));
        $a = $this->user('a@example.com');
        $email = $this->template([$a]);

        $make = fn () => ClientReportEmailSchedule::create([
            'client_report_email_id' => $email->id,
            'cadence'     => ReportEmailCadence::Weekly->value,
            'day_of_week' => 1,
            'hour'        => 9,
            'timezone'    => 'UTC',
            'is_active'   => true,
            'next_run_at' => now()->subHour(),
        ]);
        $broken = $make();
        $healthy = $make();

        $dispatcher = $this->mock(ReportEmailDispatcher::class);
        $dispatcher->shouldReceive('dispatchSchedule')
            ->withArgs(fn ($s) => $s->id === $broken->id)
            ->andThrow(new RuntimeException('boom'));
        $dispatcher->shouldReceive('dispatchSchedule')
            ->withArgs(fn ($s) => $s->id === $healthy->id)
            ->once()
            ->andReturnNull();

        $count = app(ReportEmailScheduleRunner::class)->runDue();

        $this->assertSame(1, $count);
        $this->assertTrue($healthy->fresh()->next_run_at->isFuture());
        // The broken one is left due, so the next hourly run tries it again.
        $this->assertTrue($broken->fresh()->next_run_at->isPast());
    }
}
