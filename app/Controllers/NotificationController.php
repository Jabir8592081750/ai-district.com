<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;

final class NotificationController
{
    public static function index(): void
    {
        $filter = Request::input('filter') === 'unread' ? 'unread' : 'all';
        $rows = DB::all(
            'SELECT * FROM notifications WHERE user_id = ?' . ($filter === 'unread' ? ' AND read_at IS NULL' : '') . ' ORDER BY created_at DESC LIMIT 200',
            [Auth::id()]
        );
        View::render('modules/notifications', ['title' => 'Notifications', 'rows' => $rows, 'filter' => $filter]);
    }

    public static function markRead(array $p): void
    {
        DB::run('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ? AND read_at IS NULL', [(int) $p['id'], Auth::id()]);
        View::redirect('/notifications');
    }

    public static function markAllRead(): void
    {
        $n = DB::run('UPDATE notifications SET read_at = UTC_TIMESTAMP() WHERE user_id = ? AND read_at IS NULL', [Auth::id()])->rowCount();
        Session::flash('success', $n ? "Marked {$n} as read." : 'Nothing unread.');
        View::redirect('/notifications');
    }

    public static function unreadCount(): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [Auth::id()]);
    }

    /** Used by other modules from later phases. */
    public static function notify(int $userId, string $type, string $title, ?string $body = null, ?string $link = null, string $severity = 'info'): void
    {
        DB::run(
            'INSERT INTO notifications (user_id, type, severity, title, body, link, created_at) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
            [$userId, $type, $severity, $title, $body, $link]
        );
    }
}
