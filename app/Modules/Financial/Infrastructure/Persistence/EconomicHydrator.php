<?php

namespace App\Modules\Financial\Infrastructure\Persistence;

use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\Entities\EconomicEvent;
use App\Modules\Financial\Domain\Entities\FinancialCategory;
use App\Modules\Financial\Domain\Entities\FinancialCommitment;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\Money;
use Illuminate\Support\Facades\DB;

final readonly class EconomicHydrator
{
    public function __construct(private FinancialStorage $storage) {}

    /** @param array<string,mixed> $row */
    public function event(array $row, FinancialCategory $category): EconomicEvent
    {
        return new EconomicEvent($this->storage->identity($row), (string) $row['description'], EconomicNature::from((string) $row['nature']), new Money((string) $row['amount'], (string) $row['currency']), new FinancialDate((string) $row['competence_date']), $category, (string) $row['created_by'], (string) $row['origin']);
    }

    /** @param array<string,mixed> $row */
    public function commitment(array $row, EconomicEvent $event): FinancialCommitment
    {
        $commitment = new FinancialCommitment($this->storage->identity($row), $event, new Money((string) $row['expected_amount'], (string) $row['currency']), new FinancialDate((string) $row['due_date']), new Money((string) ($row['valid_amount'] ?? $row['expected_amount'])), new Money((string) DB::table('financial_realizations as r')->where('r.organization_id', $event->identity->organizationId)->where('r.commitment_public_id', (string) $row['public_id'])->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('financial_movements as m')->whereColumn('m.organization_id', 'r.organization_id')->whereColumn('m.reverses_public_id', 'r.movement_public_id');
        })->sum('r.amount')), ($row['cancelled_at'] ?? null) !== null);
        if ($commitment->nature->value !== (string) $row['nature'] || $row['status'] !== 'pending') {
            throw new \LogicException('Unsupported financial lifecycle state.');
        }

        return $commitment;
    }
}
