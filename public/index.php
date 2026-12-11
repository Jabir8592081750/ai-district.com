<?php
declare(strict_types=1);

// Local dev server: let it serve real files (Apache does this via .htaccess).
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\IntelligenceController;
use App\Controllers\ReplyController;
use App\Controllers\ModuleController;
use App\Controllers\NotificationController;
use App\Controllers\OutlookController;
use App\Controllers\WorkerApiController;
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

if (!str_starts_with(Request::path(), '/api/')) {
    Session::start();
}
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

// Phase 2: Outlook (Work Emails)
$r->get('/emails', fn() => OutlookController::index(), ['module' => 'work_emails']);
$r->get('/emails/{id}', fn($p) => OutlookController::show($p), ['module' => 'work_emails']);
$r->post('/emails/connect', fn() => OutlookController::command('connect'), ['module' => 'work_emails', 'level' => 'manage']);
$r->post('/emails/disconnect', fn() => OutlookController::command('disconnect'), ['module' => 'work_emails', 'level' => 'manage']);
$r->post('/emails/sync', fn() => OutlookController::command('sync_inbox'), ['module' => 'work_emails', 'level' => 'manage']);
$r->post('/settings/workers', fn() => SettingsController::createWorker(), $admin);
$r->post('/settings/workers/revoke', fn() => SettingsController::revokeWorker(), $admin);
$r->post('/settings/worker-view', fn() => SettingsController::workerView(), $admin);

$r->post('/settings/ai/{provider}', fn($p) => SettingsController::aiProvider($p), $admin);
$r->post('/settings/ai/{provider}/test', fn($p) => SettingsController::aiTest($p), $admin);
$r->post('/settings/ai-options', fn() => SettingsController::aiOptions(), $admin);

// Phase 3: Email Intelligence
$rr = ['module' => 'review_replies', 'level' => 'manage'];
$r->post('/emails/{id}/analyse', fn($p) => ReplyController::emailAction($p, 'analyse'), $rr);
$r->post('/emails/{id}/manual-reply', fn($p) => ReplyController::emailAction($p, 'manual'), $rr);
$r->post('/emails/{id}/suggest-reply', fn($p) => ReplyController::emailAction($p, 'suggest'), $rr);
$r->post('/emails/{id}/read-thread', fn($p) => ReplyController::emailAction($p, 'thread'), $rr);
$r->post('/emails/{id}/complete', fn($p) => ReplyController::emailAction($p, 'complete'), ['module' => 'work_emails', 'level' => 'manage']);
$r->get('/replies', fn() => ReplyController::index(), ['module' => 'review_replies']);
$r->get('/replies/{id}', fn($p) => ReplyController::show($p), ['module' => 'review_replies']);
foreach (['save', 'approve', 'reject', 'regenerate', 'revise', 'draft'] as $act) {
    $r->post('/replies/{id}/' . $act, fn($p) => ReplyController::action($p, $act), $rr);
}
$r->get('/unattended', fn() => IntelligenceController::unattended(), ['module' => 'unattended']);
$r->post('/unattended/retry-all', fn() => IntelligenceController::retry([]), ['module' => 'unattended', 'level' => 'manage']);
$r->post('/unattended/{id}/retry', fn($p) => IntelligenceController::retry($p), ['module' => 'unattended', 'level' => 'manage']);
$r->post('/unattended/{id}/dismiss', fn($p) => IntelligenceController::dismiss($p), ['module' => 'unattended', 'level' => 'manage']);
$r->get('/workflows', fn() => IntelligenceController::workflows(), ['module' => 'workflow_history']);
$r->get('/reports', fn() => IntelligenceController::reports(), ['module' => 'reports']);
$r->post('/reports/generate', fn() => IntelligenceController::generate(), ['module' => 'reports', 'level' => 'manage']);
$r->get('/reports/{date}', fn($p) => IntelligenceController::report($p), ['module' => 'reports']);
$r->get('/reports/{date}/pdf', fn($p) => IntelligenceController::export($p, 'pdf'), ['module' => 'reports']);
$r->get('/reports/{date}/xlsx', fn($p) => IntelligenceController::export($p, 'xlsx'), ['module' => 'reports']);

// Worker API (token auth, no session/CSRF)
$api = ['auth' => false, 'csrf' => false];
$r->post('/api/worker/heartbeat', fn() => WorkerApiController::handle('heartbeat'), $api);
$r->post('/api/worker/session', fn() => WorkerApiController::handle('session'), $api);
$r->post('/api/worker/claim', fn() => WorkerApiController::handle('claim'), $api);
$r->post('/api/worker/commands/{id}/finish', fn($p) => WorkerApiController::handle('finish', $p), $api);
$r->post('/api/worker/sync/start', fn() => WorkerApiController::handle('sync_start'), $api);
$r->post('/api/worker/sync/{id}/items', fn($p) => WorkerApiController::handle('sync_items', $p), $api);
$r->post('/api/worker/thread', fn() => WorkerApiController::handle('thread'), $api);
$r->post('/api/worker/sync/{id}/finish', fn($p) => WorkerApiController::handle('sync_finish', $p), $api);

// Modules from later phases: honest status pages, permission-checked.
foreach (Modules::ALL as $key => $m) {
    if (!Modules::built($key)) {
        $r->get($m['path'], fn() => ModuleController::upcoming($key), ['module' => $key]);
    }
}

$r->dispatch(Request::method(), Request::path());
