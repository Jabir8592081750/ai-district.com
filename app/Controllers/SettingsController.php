<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Isolation;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;

final class SettingsController
{
    public static function index(): void
    {
        $u = Auth::user();
        $settings = [];
        foreach (DB::all('SELECT setting_key, setting_value FROM settings') as $r) {
            $settings[$r['setting_key']] = $r['setting_value'];
        }
        View::render('settings/index', [
            'title' => 'Settings',
            'u' => $u,
            'settings' => $settings,
            'sessions' => DB::all('SELECT * FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY last_seen_at DESC', [$u['id']]),
            'currentSession' => $u['session_id'],
            'system' => Auth::isAdmin() ? self::systemInfo() : null,
        ]);
    }

    public static function profile(): void
    {
        $name = Request::input('name');
        $theme = in_array(Request::input('theme'), ['system', 'light', 'dark'], true) ? Request::input('theme') : 'system';
        if ($name === '' || mb_strlen($name) > 120) {
            Session::flash('error', 'Enter your name.');
            View::redirect('/settings');
        }
        DB::run('UPDATE users SET name = ?, theme = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$name, $theme, Auth::id()]);
        Audit::record('user.profile_updated', 'user', (string) Auth::id());
        Session::flash('success', 'Profile saved.');
        View::redirect('/settings');
    }

    public static function theme(): void
    {
        $theme = in_array(Request::input('theme'), ['system', 'light', 'dark'], true) ? Request::input('theme') : 'system';
        DB::run('UPDATE users SET theme = ? WHERE id = ?', [$theme, Auth::id()]);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'theme' => $theme]);
    }

    public static function password(): void
    {
        $row = DB::one('SELECT password_hash FROM users WHERE id = ?', [Auth::id()]);
        if (!password_verify(Request::raw('current_password'), $row['password_hash'])) {
            Session::flash('error', 'Current password is incorrect.');
            View::redirect('/settings#security');
        }
        $new = Request::raw('password');
        if ($err = Auth::validatePassword($new)) {
            Session::flash('error', $err);
            View::redirect('/settings#security');
        }
        if ($new !== Request::raw('password_confirmation')) {
            Session::flash('error', 'Passwords do not match.');
            View::redirect('/settings#security');
        }
        DB::run('UPDATE users SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), Auth::id()]);
        // Sign out every other session.
        DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [Auth::id(), Auth::user()['session_id']]);
        Audit::record('user.password_changed', 'user', (string) Auth::id());
        Session::flash('success', 'Password changed. Other sessions were signed out.');
        View::redirect('/settings#security');
    }

    public static function revokeSession(): void
    {
        $id = Request::input('session');
        DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND user_id = ?', [$id, Auth::id()]);
        Audit::record('user.session_revoked', 'user', (string) Auth::id());
        Session::flash('success', 'Session signed out.');
        View::redirect('/settings#security');
    }

    /** Admin: Inbox Intelligence settings used from Phase 2/3 onward. */
    public static function inbox(): void
    {
        $folders = array_values(array_filter(array_map('trim', explode(',', Request::input('excluded_folders')))));
        $folders = array_slice(array_map(fn($f) => mb_substr($f, 0, 100), $folders), 0, 50);
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', Request::input('report_time')) ? Request::input('report_time') : '19:30';
        $category = mb_substr(Request::input('working_category') ?: 'Working', 0, 60);

        $old = DB::all("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('inbox_excluded_folders','daily_inbox_report_time','working_category_name')");
        foreach (['inbox_excluded_folders' => json_encode($folders), 'daily_inbox_report_time' => $time, 'working_category_name' => $category] as $k => $v) {
            DB::run(
                'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                [$k, $v, Auth::id()]
            );
        }
        Audit::record('settings.inbox_updated', 'settings', null, ['previous' => array_column($old, 'setting_value', 'setting_key'), 'excluded_folders' => $folders, 'report_time' => $time, 'working_category' => $category]);
        Session::flash('success', 'Inbox settings saved.');
        View::redirect('/settings#inbox');
    }

    /** Admin: apply pending migrations from the browser (for plans without SSH). */
    public static function migrate(): void
    {
        if (!Auth::isAdmin()) {
            http_response_code(403);
            View::render('errors/403', ['title' => 'Access denied']);
            return;
        }
        try {
            $done = \App\Core\Migrator::migrate();
            Audit::record('system.migrations_applied', 'database', null, ['migrations' => $done]);
            Session::flash('success', $done ? 'Applied: ' . implode(', ', $done) : 'No pending migrations.');
        } catch (\Throwable $e) {
            Audit::record('system.migrations_failed', 'database', null, ['error' => $e->getMessage()]);
            Session::flash('error', 'Migration failed: ' . $e->getMessage());
        }
        View::redirect('/settings#system');
    }

    private static function systemInfo(): array
    {
        try {
            $iso = Isolation::check();
        } catch (\Throwable $e) {
            $iso = ['ok' => false, 'database' => '?', 'visible' => [], 'grants' => [], 'problems' => ['Check failed: ' . $e->getMessage()]];
        }
        return [
            'php' => PHP_VERSION,
            'db_version' => (string) DB::value('SELECT VERSION()'),
            'server_tz' => (string) ini_get('date.timezone') ?: 'not set',
            'app_tz' => date_default_timezone_get(),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'isolation' => $iso,
            'migrations' => DB::all('SELECT migration, applied_at FROM schema_migrations ORDER BY migration'),
            'pending' => \App\Core\Migrator::pending(),
        ];
    }
}
