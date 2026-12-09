<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use App\Core\Env;
use App\Core\Log;

// Config lives outside the deployed code when possible, so Git redeploys never
// overwrite it: ../ai-district.env (next to public_html on Hostinger), else ./.env.
$envFile = is_file(dirname(BASE_PATH) . '/ai-district.env') ? dirname(BASE_PATH) . '/ai-district.env' : BASE_PATH . '/.env';
Env::load($envFile);

// Sessions, logs, uploads and backups. Set STORAGE_PATH outside the web root in production.
define('STORAGE_PATH', rtrim(Env::get('STORAGE_PATH', BASE_PATH . '/storage'), '/'));
foreach (['logs', 'sessions', 'uploads', 'cache', 'backups'] as $d) {
    if (!is_dir(STORAGE_PATH . '/' . $d)) {
        @mkdir(STORAGE_PATH . '/' . $d, 0700, true);
    }
}

// All presentation uses Asia/Dubai by default; the DB connection stores UTC.
date_default_timezone_set(Env::get('APP_TIMEZONE', 'Asia/Dubai'));

$debug = Env::bool('APP_DEBUG', false);
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');

set_exception_handler(static function (Throwable $e) use ($debug): void {
    Log::error('Unhandled exception', ['type' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    http_response_code(500);
    $message = $debug ? $e->getMessage() : 'Something went wrong. The error was logged.';
    $ref = Log::lastRef();
    require BASE_PATH . '/app/Views/errors/500.php';
});
