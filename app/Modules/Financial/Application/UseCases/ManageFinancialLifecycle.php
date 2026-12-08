<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\Persistence\EconomicRecordRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCorrectionWriter;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialCommand;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ManageFinancialLifecycle
{
    public function __construct(private FinancialCommand $commands, private FinancialCorrectionWriter $writer, private FinancialOperation $operation, private FinancialCommitmentRepository $commitments, private EconomicRecordRepository $events) {}

    /** @return array<string,mixed> */
    public function adjust(TenantContext $ctx, string $id, int $version, string $amount, ?string $due, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'adjust', [$id, $version, $amount, $due, $reason], fn () => $this->writer->adjust($ctx, $id, $version, new Money($amount), $due === null ? null : new FinancialDate($due), FinancialText::name($reason)));
    }

    /** @return array<string,mixed> */
    public function cancelCommitment(TenantContext $ctx, string $id, int $version, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'cancel_commitment', [$id, $version, $reason], fn () => $this->writer->cancelCommitment($ctx, $id, $version, FinancialText::name($reason)));
    }

    /** @return array<string,mixed> */
    public function cancelEvent(TenantContext $ctx, string $id, int $version, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'cancel_event', [$id, $version, $reason], fn () => $this->writer->cancelEvent($ctx, $id, $version, FinancialText::name($reason)));
    }

    /** @return array<string,mixed> */
    public function reverse(TenantContext $ctx, string $id, string $date, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'reverse', [$id, $date, $reason], fn () => $this->writer->reverse($ctx, $id, new FinancialDate($date), FinancialText::name($reason)));
    }

    /** @return FinancialPage<array<string,mixed>> */
    public function history(TenantContext $ctx, string $type, string $id, FinancialQuery $query): FinancialPage
    {
        return $this->operation->run($ctx, false, function () use ($ctx, $type, $id, $query) {
            if ($type === 'commitment') {
                $this->commitments->find($ctx, $id) ?? $this->operation->missing();
            } elseif ($type === 'event') {
                $this->events->find($ctx, $id) ?? $this->operation->missing();
            } else {
                $this->operation->missing();
            }

            return $this->writer->history($ctx, $type, $id, $query);
        });
    }
}
