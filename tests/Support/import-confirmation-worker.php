<?php

require dirname(__DIR__).'/bootstrap.php';
use App\Modules\DataImport\Application\ManageImports;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$config = config('database.connections.pgsql');
if (! app()->environment('testing') || $config['database'] !== 'bacurim_test' || $config['username'] !== 'bacurim_test' || ! empty($config['url'])) {
    throw new RuntimeException('Dedicated test database required.');
}
$ctx = new TenantContext(...json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR));
$v = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
DB::select("select set_config('application_name', ?, false)", [$argv[3]]);
echo "ready\n";
flush();
try {
    $b = app(ManageImports::class)->confirm($ctx, $v['batch'], 2, $v['key']);
    $result = ['result' => 'success', 'version' => $b['version']];
} catch (ApplicationFailure $f) {
    $result = ['result' => $f->errorCode];
}echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
