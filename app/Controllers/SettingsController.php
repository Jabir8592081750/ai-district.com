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
            'workers' => Auth::isAdmin() && DB::tableExists('workers') ? DB::all('SELECT * FROM workers ORDER BY id DESC') : [],
            'newWorkerToken' => Session::flash('worker_token'),
            'ai' => Auth::isAdmin() && DB::tableExists('ai_providers') ? self::aiInfo() : null,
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

    /** Admin: pair a new Outlook browser worker. The token is shown once and only its hash is stored. */
    public static function createWorker(): void
    {
        $name = mb_substr(Request::input('worker_name') ?: 'Outlook worker', 0, 80);
        $token = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
        $id = DB::insert(
            'INSERT INTO workers (name, token_hash, token_hint, created_by, created_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())',
            [$name, hash('sha256', $token), substr($token, -4), Auth::id()]
        );
        Audit::record('outlook.worker_paired', 'worker', (string) $id, ['name' => $name]);
        Session::flash('worker_token', $token);
        View::redirect('/settings#worker');
    }

    public static function revokeWorker(): void
    {
        $id = (int) Request::input('worker_id');
        DB::run('UPDATE workers SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND revoked_at IS NULL', [$id]);
        Audit::record('outlook.worker_revoked', 'worker', (string) $id);
        Session::flash('success', 'Worker access revoked. It can no longer reach AI District.');
        View::redirect('/settings#worker');
    }

    public static function workerView(): void
    {
        $url = Request::input('worker_view_url');
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, 'https://'))) {
            Session::flash('error', 'The worker screen address must start with https://');
            View::redirect('/settings#worker');
        }
        DB::run(
            'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES (\'worker_view_url\', ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$url, Auth::id()]
        );
        Audit::record('settings.worker_view_url', 'settings', null, ['url' => $url]);
        Session::flash('success', 'Worker screen address saved.');
        View::redirect('/settings#worker');
    }

    // ---- AI providers (Phase 3) --------------------------------------------------

    private static function aiInfo(): array
    {
        $rows = [];
        foreach (DB::all('SELECT *, api_key_enc IS NOT NULL AS has_key FROM ai_providers') as $r) {
            unset($r['api_key_enc']);
            $rows[$r['provider']] = $r;
        }
        return [
            'providers' => $rows,
            'usage' => DB::all("SELECT provider, model, COUNT(*) AS calls, SUM(ok = 0) AS failed, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, SUM(cost_usd) AS cost, SUM(cost_usd IS NULL AND ok = 1) AS untracked
                                  FROM ai_usage WHERE created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY GROUP BY provider, model ORDER BY provider, model"),
        ];
    }

    /** Admin: save one provider. A blank key field keeps the stored key; the key is never shown again. */
    public static function aiProvider(array $p): void
    {
        $provider = $p['provider'];
        $def = \App\Services\Ai::PROVIDERS[$provider] ?? null;
        if (!$def) {
            View::redirect('/settings#ai');
        }
        $row = DB::one('SELECT id, api_key_enc, model FROM ai_providers WHERE provider = ?', [$provider]);
        $key = trim(Request::raw('api_key'));
        $model = mb_substr(Request::input('model') ?: ($row['model'] ?? $def['default_model']), 0, 100);
        $enabled = Request::input('enabled') === '1' ? 1 : 0;
        $priority = max(1, min(99, (int) (Request::input('priority') ?: 10)));
        if ($key !== '' && (strlen($key) < 20 || strlen($key) > 300 || preg_match('/\s/', $key))) {
            Session::flash('error', 'That does not look like an API key. Paste the whole key without spaces.');
            View::redirect('/settings#ai');
        }
        if ($enabled && $model === '') {
            Session::flash('error', 'Enter the model name for ' . $def['label'] . '.');
            View::redirect('/settings#ai');
        }
        $remove = Request::input('remove_key') === '1';
        if (!empty($def['no_key'])) {
            $key = '';
            $remove = false;
            $row['api_key_enc'] = \App\Core\Crypto::encrypt('local'); // marks it usable; no real key needed
        }
        $enc = $remove ? null : ($key !== '' ? \App\Core\Crypto::encrypt($key) : ($row['api_key_enc'] ?? null));
        $hint = $remove ? null : ($key !== '' ? substr($key, -4) : null);
        if ($enabled && !$enc) {
            Session::flash('error', 'Add an API key before switching ' . $def['label'] . ' on.');
            View::redirect('/settings#ai');
        }
        DB::run(
            'INSERT INTO ai_providers (provider, label, api_key_enc, key_hint, model, is_enabled, priority, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE api_key_enc = VALUES(api_key_enc), key_hint = COALESCE(VALUES(key_hint), IF(VALUES(api_key_enc) IS NULL, NULL, key_hint)),
               model = VALUES(model), is_enabled = VALUES(is_enabled), priority = VALUES(priority), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$provider, $def['label'], $enc, $hint, $model, $enabled, $priority, Auth::id()]
        );
        Audit::record('settings.ai_provider_saved', 'ai_provider', $provider, ['model' => $model, 'enabled' => $enabled, 'priority' => $priority, 'key_changed' => $key !== '' || $remove]);
        self::aiIntegrationStatus();
        Session::flash('success', $def['label'] . ' saved.' . ($key !== '' ? ' The key is stored encrypted and will not be shown again.' : ''));
        View::redirect('/settings#ai');
    }

    /** Admin: send a tiny request to check the key and model work. */
    public static function aiTest(array $p): void
    {
        $row = DB::one('SELECT id, label FROM ai_providers WHERE provider = ?', [$p['provider']]);
        if (!$row) {
            Session::flash('error', 'Save the provider first.');
            View::redirect('/settings#ai');
        }
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['status'], 'properties' => ['status' => ['type' => 'string']]];
        try {
            $r = \App\Services\Ai::json('connection_test', 'You check that an API connection works.', 'Reply with {"status": "ok"}.', $schema, 'low', (int) $row['id']);
            Session::flash('success', $row['label'] . ' works (model ' . $r['model'] . ').');
        } catch (\Throwable $e) {
            Session::flash('error', $row['label'] . ' test failed: ' . $e->getMessage());
        }
        self::aiIntegrationStatus();
        View::redirect('/settings#ai');
    }

    public static function aiOptions(): void
    {
        $enabled = Request::input('ai_analysis_enabled') === '1' ? '1' : '0';
        $days = (string) max(1, min(30, (int) Request::input('ai_analysis_lookback_days')));
        foreach (['ai_analysis_enabled' => $enabled, 'ai_analysis_lookback_days' => $days] as $k => $v) {
            DB::run(
                'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                [$k, $v, Auth::id()]
            );
        }
        Audit::record('settings.ai_options', 'settings', null, ['analysis_enabled' => $enabled, 'lookback_days' => $days]);
        Session::flash('success', 'Email analysis settings saved.');
        View::redirect('/settings#ai');
    }

    private static function aiIntegrationStatus(): void
    {
        $on = \App\Services\Ai::enabledProviders();
        if (!$on) {
            \App\Services\Outlook::setIntegration('ai_providers', 'disconnected', 'No AI provider switched on. Add an API key in Settings → AI providers.');
            return;
        }
        $first = $on[0];
        $bad = $first['last_error_at'] && (!$first['last_ok_at'] || $first['last_error_at'] > $first['last_ok_at']);
        \App\Services\Outlook::setIntegration('ai_providers', $bad ? 'error' : 'connected',
            count($on) . ' provider(s) on. Main: ' . $first['label'] . ' (' . $first['model'] . ')' . ($bad ? '. Last call failed: ' . $first['last_error'] : ''), !$bad);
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
