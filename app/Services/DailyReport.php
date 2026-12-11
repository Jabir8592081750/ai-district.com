<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Daily Inbox Overview (spec: 7:30 PM Asia/Dubai).
 * Every figure is counted from stored data for that Dubai calendar day. If anything
 * prevented a complete picture, the report is marked incomplete with the real reasons.
 */
final class DailyReport
{
    public const TOTAL_LABELS = [
        'total' => 'Emails received',
        'analysed' => 'Analysed',
        'important' => 'Important',
        'action' => 'Action required',
        'waiting' => 'Waiting for someone else',
        'follow_up' => 'Follow-ups',
        'informational' => 'Information only',
        'unattended' => 'Unattended',
        'replies_ready' => 'Replies ready for review',
        'drafts_saved' => 'Drafts saved to Outlook',
        'meeting_changes' => 'Meeting / schedule changes',
        'outstanding' => 'Outstanding actions',
        'urgent' => 'Urgent',
        'failures' => 'Failures',
    ];

    /** @return array{0:string,1:string} UTC start/end of a Dubai calendar day */
    public static function window(string $date): array
    {
        $tz = new \DateTimeZone('Asia/Dubai');
        $s = (new \DateTimeImmutable($date . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'));
        return [$s->format('Y-m-d H:i:s'), $s->modify('+1 day')->format('Y-m-d H:i:s')];
    }

    public static function generate(string $date, ?int $userId = null): array
    {
        [$from, $to] = self::window($date);
        $in = 'e.received_at >= ? AND e.received_at < ?';
        $p = [$from, $to];
        $c = fn(string $where, array $extra = []) => (int) DB::value("SELECT COUNT(*) FROM emails e LEFT JOIN email_analyses a ON a.email_id = e.id WHERE {$in} AND {$where}", array_merge($p, $extra));

        $failures = [];
        $syncFails = DB::all("SELECT error_message, started_at FROM email_sync_runs WHERE status IN ('failed','partial') AND started_at >= ? AND started_at < ? ORDER BY id", $p);
        $aiFails = (int) DB::value("SELECT COUNT(*) FROM email_events WHERE event IN ('analysis.failed','reply.failed') AND created_at >= ? AND created_at < ?", $p);
        $draftFails = (int) DB::value("SELECT COUNT(*) FROM email_events WHERE event = 'draft.failed' AND created_at >= ? AND created_at < ?", $p);

        $totals = [
            'total' => $c('1=1'),
            'analysed' => $c('e.analysed_at IS NOT NULL'),
            'important' => $c('e.is_important = 1'),
            'action' => $c("a.category = 'Action Required'"),
            'waiting' => $c("a.category = 'Waiting for Someone Else'"),
            'follow_up' => $c('(a.category = \'Follow-up Required\' OR a.follow_up_required = 1)'),
            'informational' => $c("a.category = 'Information Only'"),
            'unattended' => $c("e.workflow_status IN ('Unattended','Draft Creation Failed')"),
            'replies_ready' => (int) DB::value("SELECT COUNT(*) FROM email_replies WHERE status = 'Ready for Review'"),
            'drafts_saved' => (int) DB::value("SELECT COUNT(*) FROM email_replies WHERE status = 'Saved to Outlook Drafts' AND outlook_draft_verified_at >= ? AND outlook_draft_verified_at < ?", $p),
            'meeting_changes' => $c("(a.category = 'Meeting/Schedule Update' OR a.meeting_change IS NOT NULL)"),
            'outstanding' => $c("e.workflow_status IN ('Action Required','Ready for Review','Approved','Draft Creation Failed')"),
            'urgent' => $c("a.priority = 'Urgent'"),
            'failures' => count($syncFails) + $aiFails + $draftFails,
        ];

        // Completeness checks: say exactly what is missing.
        $session = Outlook::integration('outlook_web');
        if (($session['status'] ?? null) !== 'connected') {
            $failures[] = 'Outlook is not connected (' . ($session['status_message'] ?? 'never connected') . '), so new emails may be missing.';
        }
        $lastOk = DB::value("SELECT MAX(finished_at) FROM email_sync_runs WHERE status IN ('success','partial')");
        if (!$lastOk) {
            $failures[] = 'No successful Inbox sync has run yet.';
        } elseif (strtotime($lastOk . ' UTC') < time() - 45 * 60) {
            $failures[] = 'The last successful Inbox sync was at ' . self::dubai((string) $lastOk) . ' Dubai, so emails after that are not counted.';
        }
        foreach ($syncFails as $f) {
            $failures[] = 'Sync at ' . self::dubai($f['started_at']) . ': ' . ($f['error_message'] ?: 'failed');
        }
        if (!Ai::configured()) {
            $failures[] = 'No AI provider is set up, so emails could not be analysed.';
        }
        $notAnalysed = $totals['total'] - $totals['analysed'];
        if ($notAnalysed > 0) {
            $failures[] = "{$notAnalysed} of today's emails are not analysed yet, so category counts may be low.";
        }
        if ($aiFails) {
            $failures[] = "{$aiFails} AI analysis or reply attempt(s) failed today (see Unattended Emails).";
        }
        if ($draftFails) {
            $failures[] = "{$draftFails} Outlook draft(s) could not be saved today.";
        }

        $items = DB::all(
            "SELECT e.id, e.subject, e.sender_name, e.sender_email, e.received_at, e.workflow_status, a.client, a.summary, a.required_action, a.priority, a.recommended_next_step, a.category
               FROM emails e JOIN email_analyses a ON a.email_id = e.id
              WHERE {$in} AND (e.is_important = 1 OR a.priority IN ('High','Urgent') OR a.category = 'Action Required')
              ORDER BY FIELD(a.priority, 'Urgent','High','Normal','Low'), e.received_at DESC LIMIT 100",
            $p
        );
        $items = array_map(fn($i) => [
            'id' => (int) $i['id'], 'subject' => $i['subject'], 'sender' => $i['sender_name'] ?: $i['sender_email'], 'client' => $i['client'],
            'summary' => $i['summary'], 'action' => $i['required_action'], 'priority' => $i['priority'], 'next_step' => $i['recommended_next_step'],
            'category' => $i['category'], 'status' => $i['workflow_status'], 'received_at' => $i['received_at'],
        ], $items);

        $status = $failures ? 'incomplete' : 'complete';
        $summary = sprintf('%d emails today, %d analysed, %d important, %d need action, %d urgent.', $totals['total'], $totals['analysed'], $totals['important'], $totals['action'], $totals['urgent']);
        DB::run(
            'INSERT INTO daily_reports (report_date, status, totals, items, failures, summary_text, generated_at, generated_by) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), totals = VALUES(totals), items = VALUES(items), failures = VALUES(failures), summary_text = VALUES(summary_text), generated_at = VALUES(generated_at), generated_by = VALUES(generated_by)',
            [$date, $status, json_encode($totals), json_encode($items), json_encode($failures), $summary, $userId]
        );
        Outlook::setIntegration('daily_inbox_report', $status === 'complete' ? 'connected' : 'error', "Report for {$date}: " . ($status === 'complete' ? 'complete' : 'incomplete (' . count($failures) . ' issue(s))'), true);
        return self::get($date);
    }

    public static function get(string $date): ?array
    {
        $r = DB::one('SELECT * FROM daily_reports WHERE report_date = ?', [$date]);
        if (!$r) {
            return null;
        }
        foreach (['totals', 'items', 'failures'] as $k) {
            $r[$k] = json_decode((string) $r[$k], true) ?: [];
        }
        return $r;
    }

    private static function dubai(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Dubai'))->format('H:i');
    }

    // ---- exports -----------------------------------------------------------------

    /** Rows for spreadsheet export: totals sheet + important emails sheet. */
    public static function xlsx(array $r): string
    {
        $totals = [['Daily Inbox Overview', $r['report_date']], ['Status', ucfirst($r['status'])], []];
        foreach (self::TOTAL_LABELS as $k => $label) {
            $totals[] = [$label, (int) ($r['totals'][$k] ?? 0)];
        }
        if ($r['failures']) {
            $totals[] = [];
            $totals[] = ['Why this report is incomplete'];
            foreach ($r['failures'] as $f) {
                $totals[] = [$f];
            }
        }
        $emails = [['Priority', 'Subject', 'Sender', 'Client', 'Summary', 'Required action', 'Next step', 'Category', 'Status']];
        foreach ($r['items'] as $i) {
            $emails[] = [$i['priority'], $i['subject'], $i['sender'], $i['client'], $i['summary'], $i['action'], $i['next_step'], $i['category'], $i['status']];
        }
        return Xlsx::build(['Overview' => $totals, 'Important emails' => $emails]);
    }

    public static function pdf(array $r): string
    {
        $pdf = new Pdf();
        $pdf->heading('Daily Inbox Overview - ' . (new \DateTimeImmutable($r['report_date']))->format('l j F Y'));
        $pdf->text('Status: ' . ucfirst($r['status']) . '   Generated ' . self::dubai($r['generated_at']) . ' Dubai', 9);
        $pdf->space();
        if ($r['failures']) {
            $pdf->subheading('Why this report is incomplete');
            foreach ($r['failures'] as $f) {
                $pdf->text('- ' . $f, 9);
            }
            $pdf->space();
        }
        $pdf->subheading('Totals');
        foreach (self::TOTAL_LABELS as $k => $label) {
            $pdf->text(str_pad($label, 34, '.') . ' ' . (int) ($r['totals'][$k] ?? 0), 10, true);
        }
        $pdf->space();
        $pdf->subheading('Important emails (' . count($r['items']) . ')');
        foreach ($r['items'] as $i) {
            $pdf->text('[' . $i['priority'] . '] ' . ($i['subject'] ?: '(no subject)'), 10, false, true);
            $pdf->text('From: ' . ($i['sender'] ?? '') . ($i['client'] ? '   Client: ' . $i['client'] : ''), 9);
            $pdf->text('Summary: ' . $i['summary'], 9);
            if ($i['action']) {
                $pdf->text('Action: ' . $i['action'], 9);
            }
            if ($i['next_step']) {
                $pdf->text('Next step: ' . $i['next_step'], 9);
            }
            $pdf->space(4);
        }
        return $pdf->output();
    }
}
