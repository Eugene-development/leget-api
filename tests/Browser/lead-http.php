<?php

// Test-only Laravel front controller. Run from either service's own directory.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

if (! in_array(PHP_SAPI, ['cli-server', 'cli'], true) || getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'sqlite' || ! is_file(getenv('DB_DATABASE')) || ! str_ends_with(getenv('DB_DATABASE'), '/lead.sqlite')) {
    exit(2);
}
define('LARAVEL_START', microtime(true));
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.lead-test-unused');
if (PHP_SAPI === 'cli-server') {
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = Request::capture();
    $response = $kernel->handle($request);
    error_log($request->path().' '.$response->getStatusCode().' '.($response->getStatusCode() >= 400 ? substr($response->getContent(), 0, 140) : ''));
    $response->send();
    $kernel->terminate($request, $response);

    return;
}
$app->make(Kernel::class)->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== getenv('DB_DATABASE')) {
    exit(3);
}
Http::globalRequestMiddleware(function (RequestInterface $request) {
    $uri = $request->getUri();
    if ($uri->getHost() !== 'api-metrika.yandex.net') {
        throw new RuntimeException('Unexpected provider');
    }

    return $request->withUri($uri->withScheme('http')->withHost('127.0.0.1')->withPort((int) getenv('LEAD_RECEIVER')));
});
Date::setTestNow(now()->addMinutes((int) $argv[1]));
$code = Artisan::call('growth:metrika');
echo Artisan::output();
exit($code);
