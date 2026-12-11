<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * The full conversation of an email, as read from Outlook's reading pane.
 * Each message body is also split on quoted-reply headers ("From: … Sent: …" or
 * "On … wrote:") so older messages hidden in the quote chain become their own entries.
 */
final class EmailThread
{
    /** Store what the helper read. Returns the number of messages kept. */
    public static function store(string $itemId, array $raw): int
    {
        $e = DB::one('SELECT id, body_text FROM emails WHERE external_key = ?', [hash('sha256', 'Inbox|' . $itemId)]);
        if (!$e) {
            throw new \DomainException('Email not known', 404);
        }
        $messages = self::normalise($raw);
        DB::run('UPDATE emails SET thread_json = ?, thread_read_at = UTC_TIMESTAMP()' . (!$e['body_text'] && $raw ? ', body_text = ?' : '') . ' WHERE id = ?',
            array_merge([json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)], !$e['body_text'] && $raw ? [mb_substr((string) ($raw[0]['body'] ?? ''), 0, 1000000)] : [], [$e['id']]));
        EmailIntelligence::event((int) $e['id'], 'thread.read', ['messages' => count($messages)]);
        return count($messages);
    }

    /** @return array<int, array{from:string,to:string,cc:string,date:string,body:string}> oldest first */
    public static function normalise(array $raw): array
    {
        $out = [];
        foreach ($raw as $m) {
            if (!is_array($m)) {
                continue;
            }
            $parts = self::splitQuotes((string) ($m['body'] ?? ''));
            $out[] = ['from' => self::s($m['from'] ?? ''), 'to' => self::s($m['to'] ?? ''), 'cc' => self::s($m['cc'] ?? ''), 'date' => self::s($m['date'] ?? ''), 'body' => $parts[0]['body']];
            foreach (array_slice($parts, 1) as $q) {
                $out[] = $q;
            }
        }
        // Drop duplicates (the same older message quoted in several replies).
        $seen = [];
        $uniq = [];
        foreach ($out as $m) {
            $k = mb_strtolower(preg_replace('/\W+/u', '', mb_substr($m['body'], 0, 160)));
            if ($k === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $uniq[] = $m;
        }
        // Order oldest first when every date parses; otherwise reverse reading-pane/quote order (newest first).
        $ts = array_map(fn($m) => self::time($m['date']), $uniq);
        if ($uniq && !in_array(null, $ts, true)) {
            array_multisort($ts, SORT_ASC, $uniq);
            return array_values($uniq);
        }
        return array_reverse($uniq);
    }

    /** @return array<int, array{from:string,to:string,cc:string,date:string,body:string}> first entry = the message's own text */
    public static function splitQuotes(string $body): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $re = '/^[ \t>]*(?:_{5,}[ \t]*\n[ \t>]*)?From:[ \t]*(?<from>[^\n]+)\n[ \t>]*(?:Sent|Date):[ \t]*(?<date>[^\n]+)\n(?:[ \t>]*To:[ \t]*(?<to>[^\n]*)\n)?(?:[ \t>]*Cc:[ \t]*(?<cc>[^\n]*)\n)?(?:[ \t>]*Subject:[ \t]*[^\n]*\n)?'
            . '|^[ \t>]*On (?<odate>[^\n]{6,80}?),? (?<ofrom>[^\n]{2,120}) wrote:[ \t]*\n/mi';
        if (!preg_match_all($re, $body, $mm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [['from' => '', 'to' => '', 'cc' => '', 'date' => '', 'body' => trim($body)]];
        }
        $parts = [['from' => '', 'to' => '', 'cc' => '', 'date' => '', 'body' => trim(substr($body, 0, $mm[0][0][1]))]];
        foreach ($mm as $i => $m) {
            $start = $m[0][1] + strlen($m[0][0]);
            $end = isset($mm[$i + 1]) ? $mm[$i + 1][0][1] : strlen($body);
            $g = fn($k) => isset($m[$k]) && $m[$k][1] >= 0 ? trim($m[$k][0]) : '';
            $parts[] = [
                'from' => self::s($g('from') ?: $g('ofrom')), 'to' => self::s($g('to')), 'cc' => self::s($g('cc')),
                'date' => self::s($g('date') ?: $g('odate')), 'body' => trim(preg_replace('/^[ \t]*>[ \t]?/m', '', substr($body, $start, $end - $start))),
            ];
        }
        return $parts;
    }

    public static function forEmail(array $e): array
    {
        $t = $e['thread_json'] ? json_decode((string) $e['thread_json'], true) : null;
        return is_array($t) ? $t : [];
    }

    private static function time(string $d): ?int
    {
        if ($d === '') {
            return null;
        }
        $d = preg_replace('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*,?\s+/i', '', $d);
        try {
            return (new \DateTimeImmutable($d, new \DateTimeZone('Asia/Dubai')))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function s(mixed $v): string
    {
        return mb_substr(trim((string) $v), 0, 500);
    }
}
