<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Env;
use App\Core\Mailer;
use App\Core\Migrator;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;

final class AuthController
{
    public static function loginForm(): void
    {
        View::render('auth/login', ['title' => 'Sign in', 'registration' => Env::bool('REGISTRATION_ENABLED')], 'guest');
    }

    public static function login(): void
    {
        $r = Auth::attempt(Request::input('email'), Request::raw('password'));
        if (!$r['ok']) {
            Session::flash('error', $r['error']);
            Session::flash('old_email', Request::input('email'));
            View::redirect('/login');
        }
        $to = Session::get('intended', '/');
        Session::forget('intended');
        View::redirect(is_string($to) && str_starts_with($to, '/') && !str_starts_with($to, '//') ? $to : '/');
    }

    public static function logout(): void
    {
        Auth::logout();
        Session::start();
        Session::flash('success', 'You have been signed out.');
        View::redirect('/login');
    }

    public static function registerForm(): void
    {
        if (!Env::bool('REGISTRATION_ENABLED')) {
            View::redirect('/login');
        }
        View::render('auth/register', ['title' => 'Create account'], 'guest');
    }

    public static function register(): void
    {
        if (!Env::bool('REGISTRATION_ENABLED')) {
            View::redirect('/login');
        }
        if (RateLimiter::tooMany('register:' . Request::ip(), 5, 60)) {
            Session::flash('error', 'Too many sign-ups from this network. Try again later.');
            View::redirect('/register');
        }
        RateLimiter::hit('register:' . Request::ip());
        $name = Request::input('name');
        $email = strtolower(Request::input('email'));
        $password = Request::raw('password');

        $err = self::validateNewUser($name, $email, $password, Request::raw('password_confirmation'));
        if ($err) {
            Session::flash('error', $err);
            View::redirect('/register');
        }
        if (!DB::value('SELECT id FROM users WHERE email = ?', [$email])) {
            $id = self::createUser($name, $email, $password, 'user', false);
            self::sendVerification($id, $email);
            Audit::record('auth.register', 'user', (string) $id, [], $id);
        }
        // Same response whether or not the email exists, so accounts can't be enumerated.
        Session::flash('success', 'Check your email for a verification link to finish creating your account.');
        View::redirect('/login');
    }

    public static function verify(): void
    {
        $row = self::consumeToken(Request::input('token'), 'verify_email');
        if (!$row) {
            Session::flash('error', 'That verification link is invalid or has expired.');
            View::redirect('/login');
        }
        DB::run('UPDATE users SET email_verified_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = ?', [$row['user_id']]);
        Audit::record('auth.email_verified', 'user', (string) $row['user_id'], [], (int) $row['user_id']);
        Session::flash('success', 'Email verified. You can sign in now.');
        View::redirect('/login');
    }

    public static function forgotForm(): void
    {
        View::render('auth/forgot', ['title' => 'Reset password'], 'guest');
    }

    public static function forgot(): void
    {
        $email = strtolower(Request::input('email'));
        $bucket = 'forgot:' . Request::ip();
        if (!RateLimiter::tooMany($bucket, 5, 60)) {
            RateLimiter::hit($bucket);
            $user = DB::one("SELECT id, email FROM users WHERE email = ? AND status = 'active'", [$email]);
            if ($user) {
                $token = self::issueToken((int) $user['id'], 'reset_password', 60);
                $link = rtrim((string) Env::get('APP_URL'), '/') . '/reset-password?token=' . $token;
                $sent = Mailer::send($user['email'], 'Reset your AI District password', "A password reset was requested for your AI District account.\n\nReset it here (valid for 60 minutes):\n{$link}\n\nIf you didn't ask for this, ignore this email.");
                Audit::record('auth.reset_requested', 'user', (string) $user['id'], ['mail_sent' => $sent['ok']], (int) $user['id']);
            }
        }
        Session::flash('success', 'If that email has an account, a reset link is on its way.');
        View::redirect('/login');
    }

    public static function resetForm(): void
    {
        View::render('auth/reset', ['title' => 'Choose a new password', 'token' => Request::input('token')], 'guest');
    }

    public static function reset(): void
    {
        $token = Request::input('token');
        $password = Request::raw('password');
        if ($err = Auth::validatePassword($password)) {
            Session::flash('error', $err);
            View::redirect('/reset-password?token=' . urlencode($token));
        }
        if ($password !== Request::raw('password_confirmation')) {
            Session::flash('error', 'Passwords do not match.');
            View::redirect('/reset-password?token=' . urlencode($token));
        }
        $row = self::consumeToken($token, 'reset_password');
        if (!$row) {
            Session::flash('error', 'That reset link is invalid or has expired.');
            View::redirect('/forgot-password');
        }
        DB::run('UPDATE users SET password_hash = ?, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
        DB::run('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$row['user_id']]);
        Audit::record('auth.password_reset', 'user', (string) $row['user_id'], [], (int) $row['user_id']);
        Session::flash('success', 'Password updated. Sign in with your new password.');
        View::redirect('/login');
    }

    /**
     * First-run setup. Runs migrations and creates the first admin for the
     * mailbox named in SETUP_ADMIN_EMAIL. No password is entered here: the admin
     * receives a one-time link to choose it, so only the mailbox owner can finish.
     */
    public static function setupForm(): void
    {
        View::render('auth/setup', ['title' => 'Set up AI District', 'state' => self::setupState()], 'guest');
    }

    public static function setup(): void
    {
        $state = self::setupState();
        if ($state['locked']) {
            View::redirect('/login');
        }
        Migrator::migrate(); // idempotent, non-destructive; rate_limits must exist before limiting
        if (RateLimiter::tooMany('setup:' . Request::ip(), 5, 60)) {
            Session::flash('error', 'Too many attempts. Try again in an hour.');
            View::redirect('/setup');
        }
        RateLimiter::hit('setup:' . Request::ip());
        if ((int) DB::value('SELECT COUNT(*) FROM users') > 0) {
            View::redirect('/login');
        }
        $name = Request::input('name');
        if ($name === '' || mb_strlen($name) > 120) {
            Session::flash('error', 'Enter your name.');
            View::redirect('/setup');
        }
        $email = strtolower((string) Env::get('SETUP_ADMIN_EMAIL'));
        // Random unusable password until the owner sets one from the emailed link.
        $id = self::createUser($name, $email, bin2hex(random_bytes(32)), 'admin', false);
        $sent = self::sendPasswordSetup($id, $email);
        Audit::record('setup.first_admin_created', 'user', (string) $id, ['link_sent' => $sent], $id);
        Session::flash($sent ? 'success' : 'error', $sent
            ? 'Administrator created. We emailed ' . self::maskEmail($email) . ' a link to choose your password (valid 24 hours). Check spam if it does not arrive.'
            : 'Administrator created, but the email could not be sent. Fix mail settings, then use "Forgot password" with ' . self::maskEmail($email) . '.');
        View::redirect('/login');
    }

    /** @return array{locked:bool, pending:string[], error:?string, email:?string} */
    private static function setupState(): array
    {
        $email = Env::get('SETUP_ADMIN_EMAIL');
        try {
            $pending = Migrator::pending();
            $hasUsers = DB::tableExists('users') && (int) DB::value('SELECT COUNT(*) FROM users') > 0;
            $valid = $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL);
            return ['locked' => $hasUsers || !$valid, 'pending' => $pending, 'error' => null, 'email' => $valid ? self::maskEmail($email) : null];
        } catch (\Throwable $e) {
            return ['locked' => true, 'pending' => [], 'error' => 'Database connection failed: ' . $e->getMessage(), 'email' => null];
        }
    }

    private static function sendPasswordSetup(int $userId, string $email): bool
    {
        $token = self::issueToken($userId, 'reset_password', 60 * 24);
        $link = rtrim((string) Env::get('APP_URL'), '/') . '/reset-password?token=' . $token;
        return Mailer::send($email, 'Set your AI District password', "Your AI District administrator account is ready.\n\nChoose your password here (valid for 24 hours):\n{$link}\n\nIf you didn't expect this, ignore this email.")['ok'];
    }

    private static function maskEmail(string $email): string
    {
        [$u, $d] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($u, 0, 2) . str_repeat('•', max(1, mb_strlen($u) - 2)) . '@' . $d;
    }

    public static function validateNewUser(string $name, string $email, string $password, string $confirm): ?string
    {
        if ($name === '' || mb_strlen($name) > 120) {
            return 'Enter your name.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            return 'Enter a valid email address.';
        }
        if ($err = Auth::validatePassword($password)) {
            return $err;
        }
        return $password === $confirm ? null : 'Passwords do not match.';
    }

    public static function createUser(string $name, string $email, string $password, string $role, bool $verified): int
    {
        return DB::insert(
            'INSERT INTO users (name, email, password_hash, role, email_verified_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ' . ($verified ? 'UTC_TIMESTAMP()' : 'NULL') . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]
        );
    }

    public static function sendVerification(int $userId, string $email): bool
    {
        $token = self::issueToken($userId, 'verify_email', 60 * 24);
        $link = rtrim((string) Env::get('APP_URL'), '/') . '/verify-email?token=' . $token;
        return Mailer::send($email, 'Verify your AI District email', "Confirm your email address for AI District:\n{$link}\n\nThis link is valid for 24 hours.")['ok'];
    }

    private static function issueToken(int $userId, string $purpose, int $minutes): string
    {
        DB::run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND purpose = ? AND used_at IS NULL', [$userId, $purpose]);
        $token = bin2hex(random_bytes(32));
        DB::run(
            'INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? MINUTE, UTC_TIMESTAMP())',
            [$userId, $purpose, hash('sha256', $token), $minutes]
        );
        return $token;
    }

    private static function consumeToken(string $token, string $purpose): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $row = DB::one(
            'SELECT * FROM auth_tokens WHERE token_hash = ? AND purpose = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()',
            [hash('sha256', $token), $purpose]
        );
        if ($row) {
            DB::run('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?', [$row['id']]);
        }
        return $row;
    }
}
