<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Minimal text PDF writer (A4, Helvetica, automatic wrapping and pages).
 * Text is converted to Windows-1252; characters outside it are replaced with "?".
 */
final class Pdf
{
    private array $pages = [];
    private string $cur = '';
    private float $y = 0;
    private const W = 595.28;
    private const H = 841.89;
    private const M = 50;

    public function __construct()
    {
        $this->newPage();
    }

    public function heading(string $t): void
    {
        $this->text($t, 15, false, true);
        $this->space(4);
    }

    public function subheading(string $t): void
    {
        $this->text($t, 12, false, true);
        $this->space(2);
    }

    public function space(float $h = 8): void
    {
        $this->y -= $h;
    }

    public function text(string $t, float $size = 10, bool $mono = false, bool $bold = false): void
    {
        $font = $mono ? 'F3' : ($bold ? 'F2' : 'F1');
        $charW = $mono ? 0.6 : 0.5;
        $max = max(10, (int) floor((self::W - 2 * self::M) / ($size * $charW)));
        foreach (preg_split('/\r?\n/', $t) as $para) {
            foreach ($this->wrap($para, $max) as $line) {
                if ($this->y < self::M + $size) {
                    $this->newPage();
                }
                $this->y -= $size * 1.35;
                $this->cur .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, self::M, $this->y, $this->esc($line));
            }
        }
    }

    private function wrap(string $s, int $max): array
    {
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if ($s === '') {
            return [''];
        }
        $out = [];
        while (mb_strlen($s) > $max) {
            $cut = mb_strrpos(mb_substr($s, 0, $max), ' ');
            $cut = $cut === false || $cut < $max / 3 ? $max : $cut;
            $out[] = mb_substr($s, 0, $cut);
            $s = ltrim(mb_substr($s, $cut));
        }
        $out[] = $s;
        return $out;
    }

    private function esc(string $s): string
    {
        $s = strtr($s, ['‘' => "'", '’' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...', '•' => '-', '→' => '->']);
        $enc = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        if ($enc === false) {
            $enc = preg_replace('/[^\x20-\x7E]/', '?', $s);
        }
        return strtr($enc, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    private function newPage(): void
    {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = ' ';
        $this->y = self::H - self::M;
    }

    public function output(): string
    {
        $pages = $this->pages;
        $pages[] = $this->cur;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $n = count($pages);
        $kids = [];
        $next = 6;
        $pageObjs = [];
        foreach ($pages as $i => $content) {
            $pid = $next++;
            $cid = $next++;
            $kids[] = "{$pid} 0 R";
            $pageObjs[$pid] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $cid);
            $pageObjs[$cid] = "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count {$n} >>";
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objs[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>';
        $objs += $pageObjs;
        ksort($objs);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= 'xref' . "\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $out .= sprintf("%010d 00000 n \n", $o);
        }
        return $out . 'trailer' . "\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
