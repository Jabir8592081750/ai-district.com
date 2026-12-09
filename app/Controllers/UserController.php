<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;

/** User Management (admin only): users, roles, module permissions, sessions, activity. */
final class UserController
{
    public static function index(): void
    {
        $users = DB::all('SELECT id, name, email, role, status, email_verified_at, last_login_at, created_at FROM users ORDER BY created_at');
        View::render('users/index', ['title' => 'User Management', 'users' => $users]);
    }

    public static function create(): void
    {
        $name = Request::input('name');
        $email = strtolower(Request::input('email'));
        $role = Request::input('role') === 'admin' ? 'admin' : 'user';
        $password = Request::raw('password');

        if ($err = AuthController::validateNewUser($name, $email, $password, $password)) {
            Session::flash('error', $err);
            View::redirect('/users');
        }
        if (DB::value('SELECT id FROM users WHERE email = ?', [$email])) {
            Session::flash('error', 'A user with that email already exists.');
            View::redirect('/users');
        }
        $id = AuthController::createUser($name, $email, $password, $role, false);
        $sent = AuthController::sendVerification($id, $email);
        Audit::record('user.created', 'user', (string) $id, ['role' => $role, 'verification_sent' => $sent]);
        Session::flash($sent ? 'success' : 'error', $sent
            ? "User created. A verification email was sent to {$email}."
            : 'User created, but the verification email could not be sent. Check mail settings, then use "Mark verified" or resend.');
        View::redirect('/users/' . $id);
    }

    public static function show(array $p): void
    {
        $user = self::find((int) $p['id']);
        $perms = [];
        foreach (DB::all('SELECT module, can_view, can_manage FROM user_permissions WHERE user_id = ?', [$user['id']]) as $r) {
            $perms[$r['module']] = $r;
        }
        $roleDefaults = [];
        foreach (DB::all('SELECT module, can_view, can_manage FROM role_permissions WHERE role = ?', [$user['role']]) as $r) {
            $roleDefaults[$r['module']] = $r;
        }
        View::render('users/show', [
            'title' => $user['name'],
            'u' => $user,
            'perms' => $perms,
            'roleDefaults' => $roleDefaults,
            'modules' => Modules::ALL,
            'sessions' => DB::all('SELECT * FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() ORDER BY last_seen_at DESC', [$user['id']]),
            'activity' => DB::all('SELECT action, entity_type, entity_id, ip_address, created_at FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$user['id']]),
        ]);
    }

    public static function update(array $p): void
    {
        $user = self::find((int) $p['id']);
        $role = Request::input('role') === 'admin' ? 'admin' : 'user';
        $status = Request::input('status') === 'disabled' ? 'disabled' : 'active';
        if ((int) $user['id'] === Auth::id() && ($role !== 'admin' || $status !== 'active')) {
            Session::flash('error', "You can't remove your own admin access or disable yourself.");
            View::redirect('/users/' . $user['id']);
        }
        if ($user['role'] === 'admin' && $role !== 'admin' && (int) DB::value("SELECT COUNT(*) FROM users WHERE role='admin' AND status='active'") <= 1) {
            Session::flash('error', 'At least one active administrator is required.');
            View::redirect('/users/' . $user['id']);
        }
        DB::run('UPDATE users SET role = ?, status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?', [$role, $status, $user['id']]);
        if ($status === 'disabled') {
            DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$user['id']]);
        }
        Audit::record('user.access_changed', 'user', (string) $user['id'], ['role' => [$user['role'], $role], 'status' => [$user['status'], $status]]);
        Session::flash('success', 'User updated.');
        View::redirect('/users/' . $user['id']);
    }

    public static function permissions(array $p): void
    {
        $user = self::find((int) $p['id']);
        $posted = $_POST['perm'] ?? [];
        DB::pdo()->beginTransaction();
        DB::run('DELETE FROM user_permissions WHERE user_id = ?', [$user['id']]);
        foreach (array_keys(Modules::ALL) as $module) {
            $choice = is_array($posted) ? ($posted[$module] ?? 'default') : 'default';
            if ($choice === 'default') {
                continue;
            }
            [$view, $manage] = match ($choice) {
                'none' => [0, 0],
                'view' => [1, 0],
                'manage' => [1, 1],
                default => [null, null],
            };
            if ($view !== null) {
                DB::run('INSERT INTO user_permissions (user_id, module, can_view, can_manage) VALUES (?, ?, ?, ?)', [$user['id'], $module, $view, $manage]);
            }
        }
        DB::pdo()->commit();
        Audit::record('user.permissions_changed', 'user', (string) $user['id']);
        Session::flash('success', 'Permissions saved.');
        View::redirect('/users/' . $user['id']);
    }

    public static function markVerified(array $p): void
    {
        $user = self::find((int) $p['id']);
        DB::run('UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()) WHERE id = ?', [$user['id']]);
        Audit::record('user.marked_verified', 'user', (string) $user['id']);
        Session::flash('success', 'Email marked as verified.');
        View::redirect('/users/' . $user['id']);
    }

    public static function resendVerification(array $p): void
    {
        $user = self::find((int) $p['id']);
        $ok = AuthController::sendVerification((int) $user['id'], $user['email']);
        Session::flash($ok ? 'success' : 'error', $ok ? 'Verification email sent.' : 'Sending failed. Check mail settings and the app log.');
        View::redirect('/users/' . $user['id']);
    }

    public static function revokeSessions(array $p): void
    {
        $user = self::find((int) $p['id']);
        $n = DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$user['id']])->rowCount();
        Audit::record('user.sessions_revoked', 'user', (string) $user['id'], ['count' => $n]);
        Session::flash('success', "Signed out {$n} session(s).");
        View::redirect((int) $user['id'] === Auth::id() ? '/login' : '/users/' . $user['id']);
    }

    private static function find(int $id): array
    {
        $u = DB::one('SELECT id, name, email, role, status, email_verified_at, last_login_at, created_at FROM users WHERE id = ?', [$id]);
        if (!$u) {
            http_response_code(404);
            View::render('errors/404', ['title' => 'Not found']);
            exit;
        }
        return $u;
    }
}
