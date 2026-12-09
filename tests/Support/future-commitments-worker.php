<?php

require dirname(__DIR__).'/bootstrap.php';
use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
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
$p = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
$app->instance(FinancialClock::class, new class implements FinancialClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2027-12-09T12:00:00Z');
    }
});
DB::select("select set_config('application_name', ?, false)", [$argv[3]]);
echo "ready\n";
flush();
try {
    $future = app(ManageFutureCommitments::class);
    $value = $p['action'] === 'schedule' ? $future->schedule($ctx, $p['id'], 1, [], $p['key'], 2, '2028-01-01') : $future->generate($ctx, $p['id']);
    $result = ['result' => 'success', 'generated' => is_int($value) ? $value : null];
} catch (ApplicationFailure $e) {
    $result = ['result' => $e->errorCode];
}
echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
