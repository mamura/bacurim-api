<?php

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$failures = [];
if (! in_array(config('app.env'), ['staging', 'production'], true)) {
    $failures[] = 'APP_ENV';
}
if (config('app.debug') !== false) {
    $failures[] = 'APP_DEBUG';
}
if (! str_starts_with((string) config('app.url'), 'https://')) {
    $failures[] = 'APP_URL';
}
if (! config('session.secure') || ! config('session.encrypt') || config('session.driver') !== 'redis') {
    $failures[] = 'SESSION';
}
if (strlen((string) config('app.key')) < 32 || strlen((string) config('operations.token')) < 32) {
    $failures[] = 'SECRETS';
}
if (config('database.default') !== 'pgsql' || config('auth_security.trusted_proxies') === []) {
    $failures[] = 'DATABASE_OR_PROXY';
}
foreach ((array) config('cors.allowed_origins') as $origin) {
    if (! is_string($origin) || ! str_starts_with($origin, 'https://') || str_contains($origin, '*')) {
        $failures[] = 'CORS';
    }
}
if (config('cors.allowed_origins') === []) {
    $failures[] = 'CORS';
}
if ($failures !== []) {
    fwrite(STDERR, 'Unsafe release configuration: '.implode(', ', array_unique($failures)).PHP_EOL);
    exit(1);
}
echo "Release configuration validated.\n";
