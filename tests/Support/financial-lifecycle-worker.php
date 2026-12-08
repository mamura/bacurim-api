<?php

require dirname(__DIR__).'/bootstrap.php';
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Application\UseCases\ManageFinancialLifecycle;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\CommitmentNature;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$config = config('database.connections.pgsql');
if (! app()->environment('testing') || config('database.default') !== 'pgsql' || $config['database'] !== 'bacurim_test' || $config['username'] !== 'bacurim_test' || ! empty($config['url'])) {
    throw new RuntimeException('Dedicated test database required.');
}
$context = new TenantContext(...json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR));
$v = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
DB::select("select set_config('application_name', ?, false)", [$argv[3]]);
echo "ready\n";
flush();
try {
    $value = match ($v['action']) {
        'realize' => app(RegisterFinancialRealization::class)->execute($context, $v['commitment'], new RealizationInput($v['account'], $v['amount'], '2026-02-15', $v['version'], $v['key']), CommitmentNature::Receivable),
        'adjust' => app(ManageFinancialLifecycle::class)->adjust($context, $v['commitment'], $v['version'], '50', null, 'Concurrent discount', $v['key']),
        'cancel' => app(ManageFinancialLifecycle::class)->cancelCommitment($context, $v['commitment'], $v['version'], 'Concurrent cancellation', $v['key']),
        'reverse' => app(ManageFinancialLifecycle::class)->reverse($context, $v['movement'], '2026-03-01', 'Concurrent correction', $v['key']),
        'transfer' => app(ManageFinancialCash::class)->transfer($context, $v['account'], $v['destination'], '10', '2026-02-15', $v['key']),
    };
    $result = ['result' => 'success', 'public_id' => $value['public_id']];
} catch (ApplicationFailure $f) {
    $result = ['result' => $f->errorCode];
}
echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
