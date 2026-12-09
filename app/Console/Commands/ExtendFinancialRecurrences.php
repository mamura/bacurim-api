<?php

namespace App\Console\Commands;

use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
use App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantCapability;
use App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantJobIdentity;
use App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantJobRunner;
use Illuminate\Console\Command;

final class ExtendFinancialRecurrences extends Command
{
    protected $signature = 'financial:extend-recurrences {organization} {actor}';

    protected $description = 'Extend recurrence horizon using a freshly authorized financial actor';

    public function handle(TenantJobRunner $runner, ManageFutureCommitments $future): int
    {
        $generated = $runner->run(new TenantJobIdentity((string) $this->argument('organization'), (string) $this->argument('actor')), TenantCapability::WriteFinancial, function ($ctx) use ($future) {
            $count = 0;
            $page = 1;
            do {
                $rules = $future->list($ctx, new FinancialQuery($page, 100));
                foreach ($rules->items as $rule) {
                    $count += $future->generate($ctx, $rule['public_id']);
                }$page++;
            } while (($page - 1) * 100 < $rules->total);

            return $count;
        });
        $this->info('Generated occurrences: '.$generated);

        return self::SUCCESS;
    }
}
