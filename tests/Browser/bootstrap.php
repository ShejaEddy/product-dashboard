<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Browser\BrowserServiceProvider;

require_once __DIR__.'/../../vendor/autoload.php';

$suite = getenv('BROWSER_TEST_SUITE') ?: '';
if ($suite && ! preg_match('/^[a-z0-9-]{1,50}$/', $suite)) {
    throw new RuntimeException('Invalid disposable browser suite name.');
}
$testingRoot = __DIR__.'/../../storage/framework/testing'.($suite ? '/'.$suite : '');
@mkdir($testingRoot, 0775, true);
if (! is_file($testingRoot.'/browser.sqlite')) {
    touch($testingRoot.'/browser.sqlite');
}
$port = (int) (getenv('BROWSER_TEST_PORT') ?: 8097);
if ($port < 1024 || $port > 65535) {
    throw new RuntimeException('Invalid local test port.');
}
foreach ([
    'APP_ENV' => 'testing', 'APP_DEBUG' => 'true', 'APP_URL' => 'http://127.0.0.1:'.$port,
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('b', 32)),
    'APP_CONFIG_CACHE' => __DIR__.'/../../storage/framework/testing/no-config.php', 'APP_ROUTES_CACHE' => __DIR__.'/../../storage/framework/testing/no-routes.php',
    'DB_URL' => '', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $testingRoot.'/browser.sqlite',
    'SESSION_DRIVER' => 'database', 'SESSION_COOKIE' => 'bildau_browser_test', 'SESSION_EXPIRE_ON_CLOSE' => 'true',
    'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['browser_testing_root' => $testingRoot, 'logging.channels.single.path' => $testingRoot.'/browser-laravel.log']);
$app->register(BrowserServiceProvider::class);
if (realpath(config('database.connections.sqlite.database')) !== realpath($testingRoot.'/browser.sqlite') || ! $app->environment('testing')) {
    throw new RuntimeException('Browser tests refused a non-disposable application/database.');
}

return $app;
