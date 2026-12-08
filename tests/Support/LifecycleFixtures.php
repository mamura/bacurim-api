<?php

namespace Tests\Support;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Application\UseCases\ManageFinancialAccounts;
use App\Modules\Financial\Domain\AccountType;
use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Domain\Entities\FinancialAccount;
use App\Modules\Financial\Domain\Entities\FinancialMovement;
use App\Modules\Financial\Domain\Entities\FinancialRealization;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait LifecycleFixtures
{
    protected function cashAccount(TenantContext $ctx): FinancialAccount
    {
        return app(ManageFinancialAccounts::class)->create($ctx, 'Test cash', AccountType::Cash);
    }

    /** @return array<string,mixed> */
    protected function persistRealization(TenantContext $ctx, string $commitmentId, string $accountId, string $amount = '40'): array
    {
        return app(FinancialOperation::class)->run($ctx, true, function () use ($ctx, $commitmentId, $accountId, $amount) {
            $c = app(FinancialCommitmentRepository::class)->find($ctx, $commitmentId);
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $id = fn () => new FinancialIdentity(null, (string) Str::uuid(), $ctx->organizationId, 0, $now, $now);
            $ri = $id();
            $m = new FinancialMovement($id(), $accountId, $c->nature === CommitmentNature::Receivable ? MovementDirection::In : MovementDirection::Out, new Money($amount), new FinancialDate('2026-02-15'), $c->nature === CommitmentNature::Receivable ? 'receipt' : 'payment', $ri->publicId, $ctx->actorPublicId);

            return app(FinancialLifecycleWriter::class)->realize($ctx, new FinancialRealization($ri, $c, $m), $c->identity->version);
        });
    }
}
