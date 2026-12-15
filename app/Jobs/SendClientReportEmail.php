<?php

namespace App\Jobs;

use App\Domain\Reporting\Enums\ReportEmailSendStatus;
use App\Domain\Reporting\Services\ReportEmailComposer;
use App\Http\Middleware\SetLocale;
use App\Mail\ClientReportEmailMessage;
use App\Models\ClientReportEmailSend;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * Composes and mails the report for every recipient on a single Send
 * row. Failure mode: the Send row is flipped to `failed` with the
 * exception message and the job rethrows so the queue retries it.
 * AI summary inclusion is decided fresh by the composer at handle time
 * — if there's no approved summary, the section just doesn't render.
 *
 * Each recipient is recorded in `mailed_user_ids` as soon as their mail is
 * handed to the mailer, and a retry skips them: a failure on the third of
 * five recipients must not send the report to the first two again. Every
 * recipient gets the period stored on the Send row, so a retry the next day
 * still mails the same report.
 */
class SendClientReportEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Localizable, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 120;

    public function __construct(public int $sendId) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ReportEmailComposer $composer): void
    {
        /** @var ClientReportEmailSend|null $send */
        $send = ClientReportEmailSend::with(['email.reportingView'])->find($this->sendId);
        if (! $send) {
            return;
        }

        try {
            $recipientIds = $send->recipient_user_ids ?? [];
            $recipients   = User::whereIn('id', $recipientIds)
                ->where('is_active', true)
                ->get();

            if ($recipients->isEmpty()) {
                $send->forceFill([
                    'status' => ReportEmailSendStatus::Failed->value,
                    'error'  => 'No active recipients at send time.',
                ])->save();
                return;
            }

            $aiSummaryId = $send->ai_summary_id;
            $mailed      = array_map('intval', $send->mailed_user_ids ?? []);

            foreach ($recipients as $recipient) {
                if (in_array((int) $recipient->id, $mailed, true)) {
                    continue;
                }

                // In the recipient's language, like the UI they use: the period
                // label and column names are built here, the template renders
                // later in the queued mailable — both need the locale.
                $locale = in_array($recipient->locale, SetLocale::SUPPORTED, true)
                    ? $recipient->locale
                    : config('app.locale');

                $composed = $this->withLocale($locale, fn () => $composer->compose(
                    $send->email,
                    $recipient,
                    $send->period_from,
                    $send->period_to,
                ));

                // Capture the (per-template) AI summary id from the first compose so
                // the audit row records which summary actually went out.
                if ($aiSummaryId === null && ($composed['ai_summary'] ?? null)) {
                    $aiSummaryId = $composed['ai_summary']->id;
                }

                Mail::to($recipient->email)
                    ->locale($locale)
                    ->send(new ClientReportEmailMessage($send, $composed));

                $mailed[] = (int) $recipient->id;
                $send->forceFill(['mailed_user_ids' => $mailed])->save();
            }

            $send->forceFill([
                'status'        => ReportEmailSendStatus::Sent->value,
                'ai_summary_id' => $aiSummaryId,
                'sent_at'       => now(),
            ])->save();
        } catch (Throwable $e) {
            $send->forceFill([
                'status' => ReportEmailSendStatus::Failed->value,
                'error'  => mb_substr($e->getMessage(), 0, 1000),
            ])->save();

            throw $e;
        }
    }
}
