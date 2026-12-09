<?php
declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render(string $view, array $data = [], ?string $layout = 'app'): void
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require BASE_PATH . '/app/Views/' . $view . '.php';
        $content = ob_get_clean();
        if ($layout === null) {
            echo $content;
            return;
        }
        require BASE_PATH . '/app/Views/layouts/' . $layout . '.php';
    }

    /** Format a UTC DB timestamp in the app timezone (Asia/Dubai by default). */
    public static function dt(?string $utc, string $format = 'd M Y, H:i'): string
    {
        if (!$utc) {
            return '—';
        }
        $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format($format);
    }

    public static function redirect(string $to): never
    {
        header('Location: ' . $to);
        exit;
    }
}
