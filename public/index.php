<?php
declare(strict_types=1);

// Local dev server: let it serve real files (Apache does this via .htaccess).
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\ModuleController;
use App\Controllers\NotificationController;
use App\Controllers\SettingsController;
use App\Controllers\UserController;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;

// Security headers
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), geolocation=(), microphone=(self)');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

Session::start();
$r = new Router();

// Guest routes
$r->get('/login', fn() => AuthController::loginForm(), ['auth' => false, 'guest' => true]);
$r->post('/login', fn() => AuthController::login(), ['auth' => false, 'guest' => true]);
$r->get('/register', fn() => AuthController::registerForm(), ['auth' => false, 'guest' => true]);
$r->post('/register', fn() => AuthController::register(), ['auth' => false, 'guest' => true]);
$r->get('/verify-email', fn() => AuthController::verify(), ['auth' => false]);
$r->get('/forgot-password', fn() => AuthController::forgotForm(), ['auth' => false, 'guest' => true]);
$r->post('/forgot-password', fn() => AuthController::forgot(), ['auth' => false, 'guest' => true]);
$r->get('/reset-password', fn() => AuthController::resetForm(), ['auth' => false]);
$r->post('/reset-password', fn() => AuthController::reset(), ['auth' => false]);
$r->get('/setup', fn() => AuthController::setupForm(), ['auth' => false]);
$r->post('/setup', fn() => AuthController::setup(), ['auth' => false]);
$r->post('/logout', fn() => AuthController::logout());

// Built modules
$r->get('/', fn() => DashboardController::index(), ['module' => 'dashboard']);
$r->get('/notifications', fn() => NotificationController::index(), ['module' => 'notifications']);
$r->post('/notifications/read-all', fn() => NotificationController::markAllRead(), ['module' => 'notifications']);
$r->post('/notifications/{id}/read', fn($p) => NotificationController::markRead($p), ['module' => 'notifications']);

$r->get('/settings', fn() => SettingsController::index(), ['module' => 'settings']);
$r->post('/settings/profile', fn() => SettingsController::profile(), ['module' => 'settings']);
$r->post('/settings/theme', fn() => SettingsController::theme(), ['module' => 'settings']);
$r->post('/settings/password', fn() => SettingsController::password(), ['module' => 'settings']);
$r->post('/settings/sessions/revoke', fn() => SettingsController::revokeSession(), ['module' => 'settings']);
$r->post('/settings/migrate', fn() => SettingsController::migrate(), ['module' => 'settings', 'level' => 'manage']);
$r->post('/settings/inbox', fn() => SettingsController::inbox(), ['module' => 'settings', 'level' => 'manage']);

$admin = ['module' => 'user_management', 'level' => 'manage'];
$r->get('/users', fn() => UserController::index(), ['module' => 'user_management']);
$r->post('/users', fn() => UserController::create(), $admin);
$r->get('/users/{id}', fn($p) => UserController::show($p), ['module' => 'user_management']);
$r->post('/users/{id}', fn($p) => UserController::update($p), $admin);
$r->post('/users/{id}/permissions', fn($p) => UserController::permissions($p), $admin);
$r->post('/users/{id}/verify', fn($p) => UserController::markVerified($p), $admin);
$r->post('/users/{id}/resend', fn($p) => UserController::resendVerification($p), $admin);
$r->post('/users/{id}/sessions/revoke', fn($p) => UserController::revokeSessions($p), $admin);

// Modules from later phases: honest status pages, permission-checked.
foreach (Modules::ALL as $key => $m) {
    if (!Modules::built($key)) {
        $r->get($m['path'], fn() => ModuleController::upcoming($key), ['module' => $key]);
    }
}

$r->dispatch(Request::method(), Request::path());
