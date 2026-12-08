<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\FinancialCommand;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Domain\Entities\FinancialMovement;
use App\Modules\Financial\Domain\Entities\FinancialRealization;
use App\Modules\Financial\Domain\FinancialStatus;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class RegisterFinancialRealization
{
    public function __construct(private FinancialCommitmentRepository $commitments, private FinancialAccountRepository $accounts, private FinancialLifecycleWriter $writer, private FinancialCommand $commands, private FinancialOperation $operation, private FinancialClock $clock, private FinancialIds $ids) {}

    /** @return array<string,mixed> */
    public function execute(TenantContext $context, string $commitmentId, RealizationInput $input, CommitmentNature $nature): array
    {
        return $this->commands->run($context, $input->idempotencyKey, 'realize', [$commitmentId, $nature->value, $input->accountPublicId, $input->amount, $input->effectiveDate, $input->version], fn () => $this->record($context, $commitmentId, $input, $nature));
    }

    /**
     * @internal Used inside an authorized idempotent command, including immediate creation.
     *
     * @return array<string,mixed>
     */
    public function record(TenantContext $context, string $commitmentId, RealizationInput $input, CommitmentNature $nature): array
    {
        return $this->operation->run($context, true, function () use ($context, $commitmentId, $input, $nature) {
            $c = $this->commitments->find($context, $commitmentId) ?? $this->operation->missing();
            if ($c->identity->version !== $input->version) {
                $this->operation->conflict('financial.concurrent_update', 'The commitment was changed by another operation.');
            }
            if ($c->cancelled) {
                $this->operation->conflict('financial.commitment_cancelled', 'The commitment is cancelled.');
            }
            if ($c->nature !== $nature) {
                $this->operation->conflict('financial.direction', 'Payment or receipt does not match the commitment nature.');
            }
            $a = $this->accounts->find($context, $input->accountPublicId) ?? $this->operation->missing();
            if ($a->status !== FinancialStatus::Active) {
                $this->operation->conflict('financial.account_inactive', 'An active account is required.');
            }
            $amount = new Money($input->amount);
            $amount->requirePositive();
            $date = new FinancialDate($input->effectiveDate);
            if ($amount->minor > $c->pendingAmount()->minor) {
                $this->operation->conflict('financial.balance_exceeded', 'Amount exceeds the pending commitment balance.');
            }
            $now = $this->clock->now();
            $id = fn () => new FinancialIdentity(null, $this->ids->generate(), $context->organizationId, 0, $now, $now);
            $ri = $id();
            $m = new FinancialMovement($id(), $a->identity->publicId, $nature === CommitmentNature::Receivable ? MovementDirection::In : MovementDirection::Out, $amount, $date, $nature === CommitmentNature::Receivable ? 'receipt' : 'payment', $ri->publicId, $context->actorPublicId);
            $result = $this->writer->realize($context, new FinancialRealization($ri, $c, $m), $input->version);
            $updated = $this->commitments->find($context, $c->identity->publicId) ?? $this->operation->missing();

            return [...$result, 'commitment' => ['public_id' => $updated->identity->publicId, 'version' => $updated->identity->version, 'status' => $updated->balance()->status(), 'valid_amount' => $updated->balance()->validAmount->amount, 'realized_amount' => $updated->balance()->realizedAmount->amount, 'pending_amount' => $updated->pendingAmount()->amount]];
        });
    }
}
