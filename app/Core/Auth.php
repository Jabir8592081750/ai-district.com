<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    private static ?array $user = null;
    private static bool $resolved = false;

    /** @return array{ok:bool,error?:string,user?:array} */
    public static function attempt(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $max = Env::int('LOGIN_MAX_ATTEMPTS', 5);
        $window = Env::int('LOGIN_LOCKOUT_MINUTES', 15);
        $buckets = ['login:ip:' . Request::ip(), 'login:email:' . $email];

        foreach ($buckets as $b) {
            if (RateLimiter::tooMany($b, $max, $window)) {
                Audit::record('auth.login_locked', 'user', null, ['email' => $email]);
                return ['ok' => false, 'error' => "Too many attempts. Try again in {$window} minutes."];
            }
        }

        $user = DB::one('SELECT * FROM users WHERE email = ? LIMIT 1', [$email]);
        // Verify against a dummy hash when the user is unknown, so timing doesn't reveal accounts.
        $hash = $user['password_hash'] ?? password_hash(random_bytes(16), PASSWORD_DEFAULT);
        $valid = password_verify($password, $hash) && $user !== null;

        if (!$valid) {
            foreach ($buckets as $b) {
                RateLimiter::hit($b);
            }
            Audit::record('auth.login_failed', 'user', $user ? (string) $user['id'] : null, ['email' => $email]);
            return ['ok' => false, 'error' => 'Email or password is incorrect.'];
        }
        if ($user['status'] !== 'active') {
            Audit::record('auth.login_blocked', 'user', (string) $user['id'], ['status' => $user['status']], (int) $user['id']);
            return ['ok' => false, 'error' => 'This account is disabled. Contact an administrator.'];
        }
        if ($user['email_verified_at'] === null) {
            return ['ok' => false, 'error' => 'Please verify your email address first. Check your inbox for the link.'];
        }

        foreach ($buckets as $b) {
            RateLimiter::clear($b);
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            DB::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        self::login($user);
        return ['ok' => true, 'user' => $user];
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        $sid = bin2hex(random_bytes(32));
        DB::run(
            'INSERT INTO user_sessions (id, user_id, ip_address, user_agent, created_at, last_seen_at, expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? MINUTE)',
            [hash('sha256', $sid), $user['id'], Request::ip(), substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), Env::int('SESSION_LIFETIME_MINUTES', 120)]
        );
        DB::run('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$user['id']]);
        Session::put('uid', (int) $user['id']);
        Session::put('sid', $sid);
        self::$user = null;
        self::$resolved = false;
        Audit::record('auth.login', 'user', (string) $user['id'], [], (int) $user['id']);
    }

    public static function logout(string $reason = 'user'): void
    {
        $sid = Session::get('sid');
        if (is_string($sid)) {
            DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE id = ?', [hash('sha256', $sid)]);
        }
        if (self::id()) {
            Audit::record('auth.logout', 'user', (string) self::id(), ['reason' => $reason]);
        }
        Session::destroy();
        self::$user = null;
        self::$resolved = true;
    }

    public static function user(): ?array
    {
        if (self::$resolved) {
            return self::$user;
        }
        self::$resolved = true;
        $uid = Session::get('uid');
        $sid = Session::get('sid');
        if (!is_int($uid) || !is_string($sid)) {
            return null;
        }
        $row = DB::one(
            'SELECT s.id AS session_id, s.last_seen_at, s.expires_at, s.revoked_at, u.*
               FROM user_sessions s JOIN users u ON u.id = s.user_id
              WHERE s.id = ? AND s.user_id = ? LIMIT 1',
            [hash('sha256', $sid), $uid]
        );
        $idle = Env::int('SESSION_IDLE_MINUTES', 30) * 60;
        if (
            !$row || $row['revoked_at'] !== null || $row['status'] !== 'active'
            || strtotime($row['expires_at'] . ' UTC') < time()
            || strtotime($row['last_seen_at'] . ' UTC') < time() - $idle
        ) {
            if ($row && $row['revoked_at'] === null) {
                DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE id = ?', [$row['session_id']]);
            }
            Session::destroy();
            Session::start();
            Session::flash('error', 'Your session expired. Please sign in again.');
            return null;
        }
        DB::run('UPDATE user_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE id = ?', [$row['session_id']]);
        unset($row['password_hash']);
        self::$user = $row;
        return $row;
    }

    public static function id(): ?int
    {
        $u = self::$resolved ? self::$user : (Session::get('uid') ? self::user() : null);
        return $u ? (int) $u['id'] : null;
    }

    public static function isAdmin(): bool
    {
        return (self::user()['role'] ?? null) === 'admin';
    }

    /** Module-level permission check. Admins can do everything. */
    public static function can(string $module, string $level = 'view'): bool
    {
        $u = self::user();
        if (!$u) {
            return false;
        }
        if ($u['role'] === 'admin') {
            return true;
        }
        $col = $level === 'manage' ? 'can_manage' : 'can_view';
        $override = DB::value("SELECT {$col} FROM user_permissions WHERE user_id = ? AND module = ?", [$u['id'], $module]);
        if ($override !== null) {
            return (bool) $override;
        }
        return (bool) DB::value("SELECT {$col} FROM role_permissions WHERE role = ? AND module = ?", [$u['role'], $module]);
    }

    /** Same rule as can(), for a given user id (used by the scheduler, where nobody is signed in). */
    public static function userCan(int $userId, string $module, string $level = 'view'): bool
    {
        $u = DB::one("SELECT id, role FROM users WHERE id = ? AND status = 'active'", [$userId]);
        if (!$u) {
            return false;
        }
        if ($u['role'] === 'admin') {
            return true;
        }
        $col = $level === 'manage' ? 'can_manage' : 'can_view';
        $override = DB::value("SELECT {$col} FROM user_permissions WHERE user_id = ? AND module = ?", [$userId, $module]);
        return $override !== null ? (bool) $override : (bool) DB::value("SELECT {$col} FROM role_permissions WHERE role = ? AND module = ?", [$u['role'], $module]);
    }

    public static function validatePassword(string $password): ?string
    {
        if (strlen($password) < 12) {
            return 'Password must be at least 12 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Password must contain letters and numbers.';
        }
        return null;
    }
}
