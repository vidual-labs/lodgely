<?php

namespace App\Domain\Reporting\Services;

use App\Domain\Ai\Enums\AiSummaryKind;
use App\Domain\Ai\Enums\AiSummaryStatus;
use App\Domain\Reporting\Enums\ReportColumn;
use App\Models\AiSummary;
use App\Models\ClientReportEmail;
use App\Models\ClientReportingView;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Assembles the data block a report-email view (or in-app preview)
 * needs: resolved period, metric rows + KPI totals, the latest
 * operator-approved AI summary, the rendered intro HTML, and the
 * resolved subject line. The recipient is passed in so any per-client
 * Lead visibility (via `Lead::scopeVisibleTo()` inside the builder) is
 * honored.
 */
class ReportEmailComposer
{
    public function __construct(private ClientViewDataBuilder $builder) {}

    /** The template's report length in months, clamped to 1-24. */
    public static function periodMonths(ClientReportEmail $email): int
    {
        return max(1, min(24, (int) $email->period_months));
    }

    /**
     * The reporting period for a send made at $now: from the first day of
     * the month ($months - 1) months back, to the end of today.
     *
     * subMonthsNoOverflow: on the 29th-31st a plain subMonths() overflows
     * (31 Dec minus one month is "31 Nov" = 1 Dec), which cut the period
     * short by a whole month.
     *
     * @return array{0: Carbon, 1: Carbon}  [from, to]
     */
    public static function periodFor(ClientReportEmail $email, ?CarbonInterface $now = null): array
    {
        $now = Carbon::instance($now ?? now());

        return [
            $now->copy()->subMonthsNoOverflow(self::periodMonths($email) - 1)->startOfMonth(),
            $now->copy()->endOfDay(),
        ];
    }

    /**
     * @return array{
     *   email: ClientReportEmail,
     *   recipient: User,
     *   period: array{from: string, to: string, label: string},
     *   intro_html: ?string,
     *   columns: array<int, ReportColumn>,
     *   rows: Collection,
     *   totals: array<string, mixed>,
     *   ai_summary: ?AiSummary,
     *   currency: string,
     *   subject: string,
     * }
     */
    public function compose(
        ClientReportEmail $email,
        User $recipient,
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
    ): array {
        $months = self::periodMonths($email);
        if ($from === null || $to === null) {
            [$from, $to] = self::periodFor($email);
        }
        $from = Carbon::instance($from)->startOfDay();
        $to = Carbon::instance($to)->endOfDay();

        $period = [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            // translatedFormat: month names in the recipient's language (the
            // job composes inside their locale); identical to format() in English.
            'label' => $months === 1
                ? $from->translatedFormat('F Y')
                : $from->translatedFormat('M Y').' – '.$to->translatedFormat('M Y'),
        ];

        $columns = [];
        $rows = collect();
        $totals = [];

        if ($email->client_reporting_view_id) {
            /** @var ClientReportingView|null $view */
            $view = $email->reportingView;

            if ($view) {
                $columns = $view->columnEnums();
                $rows = $this->builder->build(
                    $view,
                    $recipient,
                    (int) $email->tenant_id,
                    $period['from'],
                    $period['to'],
                );
                $totals = $this->builder->totals($rows, $columns);
            }
        }

        $aiSummary = null;
        if ($email->include_ai_summary && $email->client_reporting_view_id) {
            $aiSummary = AiSummary::query()
                ->where('tenant_id', $email->tenant_id)
                ->where('kind', AiSummaryKind::ReportView->value)
                ->where('subject_type', ClientReportingView::class)
                ->where('subject_id', $email->client_reporting_view_id)
                ->whereIn('status', [
                    AiSummaryStatus::Approved->value,
                    AiSummaryStatus::Shared->value,
                ])
                ->latest('approved_at')
                ->first();
        }

        return [
            'email' => $email,
            'recipient' => $recipient,
            'period' => $period,
            'intro_html' => $email->intro_markdown
                ? $this->renderIntroHtml($email->intro_markdown)
                : null,
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
            'ai_summary' => $aiSummary,
            'currency' => $this->builder->dominantCurrencyForUser((int) $email->tenant_id, $recipient),
            'subject' => $this->renderSubject($email, $recipient, $period['label']),
        ];
    }

    /**
     * Tags kept in the rendered intro. Everything CommonMark can emit that we
     * don't want in an email body (images, tables, raw markup) is dropped.
     */
    private const INTRO_ALLOWED_TAGS = '<p><br><strong><em><ul><ol><li><a><h1><h2><h3><h4><blockquote><code><pre>';

    /**
     * Render the operator-authored intro to the HTML that goes, unescaped, into
     * the client's email and the in-app preview (see
     * resources/views/mail/client-report.blade.php).
     *
     * The dangerous input is a link with a script-bearing scheme, or raw HTML
     * carrying an event handler. CommonMark handles both properly and we let it:
     * `allow_unsafe_links` drops javascript:/data:/vbscript: hrefs, and
     * `html_input => strip` means raw HTML in the source never reaches the
     * output at all. strip_tags() then bounds the tag set as defence in depth.
     *
     * This replaced a hand-rolled regex pass over the rendered HTML, which had
     * two holes: it only matched *quoted* href values, so
     * `<a href=javascript:…>` slipped through untouched, and for a link whose
     * scheme did pass it re-emitted the original tag verbatim — carrying any
     * `onclick=` along with it. Both survived strip_tags(), which filters tags
     * but never attributes. Don't reintroduce regex sanitizing here.
     */
    private function renderIntroHtml(string $markdown): string
    {
        $html = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return strip_tags($html, self::INTRO_ALLOWED_TAGS);
    }

    private function renderSubject(ClientReportEmail $email, User $recipient, string $periodLabel): string
    {
        $tpl = $email->subject_template ?: 'Your {{period}} report';

        return strtr($tpl, [
            '{{period}}' => $periodLabel,
            '{{client}}' => $recipient->name ?? '',
            '{{name}}' => $email->name ?? '',
        ]);
    }
}
