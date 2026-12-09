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

Env::load(BASE_PATH . '/.env');

// All presentation uses Asia/Dubai by default; the DB connection stores UTC.
date_default_timezone_set(Env::get('APP_TIMEZONE', 'Asia/Dubai'));

$debug = Env::bool('APP_DEBUG', false);
error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', BASE_PATH . '/storage/logs/php-error.log');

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
