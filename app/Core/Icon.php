<?php
declare(strict_types=1);

namespace App\Core;

/** Minimal stroke icon set (original, 24px grid). */
final class Icon
{
    private const PATHS = [
        'grid' => 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
        'spark' => 'M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 16l.8 2.2L22 19l-2.2.8L19 22l-.8-2.2L16 19l2.2-.8z',
        'folder' => 'M3 6a1 1 0 011-1h5l2 2h9a1 1 0 011 1v10a1 1 0 01-1 1H4a1 1 0 01-1-1z',
        'bolt' => 'M13 2L4 14h7l-1 8 9-12h-7z',
        'mail' => 'M3 6h18v12H3zM3 7l9 6 9-6',
        'reply' => 'M10 8L4 13l6 5M4 13h11a5 5 0 015 5v1',
        'alert' => 'M12 3l10 18H2zM12 10v5M12 18v.5',
        'calendar' => 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4',
        'check' => 'M4 12l5 5L20 6',
        'mic' => 'M12 3a3 3 0 013 3v6a3 3 0 01-6 0V6a3 3 0 013-3zM5 11a7 7 0 0014 0M12 18v3',
        'history' => 'M3 12a9 9 0 109-9 9 9 0 00-6.4 2.6L3 8M3 3v5h5M12 7v5l3 3',
        'users' => 'M9 11a4 4 0 100-8 4 4 0 000 8zM2 21a7 7 0 0114 0M17 11a3 3 0 000-6M22 21a6 6 0 00-4-5.7',
        'building' => 'M4 21V4h10v17M14 9h6v12M8 8h2M8 12h2M8 16h2M2 21h20',
        'refresh' => 'M20 11a8 8 0 00-14.9-3M4 4v4h4M4 13a8 8 0 0014.9 3M20 20v-4h-4',
        'doc' => 'M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6',
        'image' => 'M3 5h18v14H3zM3 16l5-5 4 4 3-3 6 6M15 9.5a1.5 1.5 0 100-.01',
        'chart' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
        'bell' => 'M6 16V11a6 6 0 0112 0v5l2 2H4zM10 20a2 2 0 004 0',
        'flow' => 'M5 6a2 2 0 100-.01M19 18a2 2 0 100-.01M5 8v4a4 4 0 004 4h8',
        'cog' => 'M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 01-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 010-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 014 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 010 4h-.1a1.7 1.7 0 00-1.5 1z',
        'shield' => 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z',
        'menu' => 'M4 7h16M4 12h16M4 17h16',
        'sun' => 'M12 17a5 5 0 100-10 5 5 0 000 10zM12 1v2M12 21v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M1 12h2M21 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4',
        'moon' => 'M21 12.8A9 9 0 1111.2 3a7 7 0 009.8 9.8z',
        'logout' => 'M15 4h4v16h-4M10 17l5-5-5-5M15 12H3',
    ];

    public static function svg(string $name, string $class = 'icon'): string
    {
        $d = self::PATHS[$name] ?? self::PATHS['grid'];
        return '<svg class="' . $class . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $d . '"/></svg>';
    }
}
