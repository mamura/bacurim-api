<?php

namespace Tests\Unit\Financial;

use App\Modules\Financial\Domain\AccountType;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\Entities\EconomicEvent;
use App\Modules\Financial\Domain\Entities\FinancialAccount;
use App\Modules\Financial\Domain\Entities\FinancialCategory;
use App\Modules\Financial\Domain\Entities\FinancialCommitment;
use App\Modules\Financial\Domain\Entities\FinancialMovement;
use App\Modules\Financial\Domain\Entities\FinancialRealization;
use App\Modules\Financial\Domain\Entities\FinancialTransfer;
use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('security')]
class LifecycleDomainTest extends TestCase
{
    private function identity(int $n, int $org = 1): FinancialIdentity
    {
        $d = new \DateTimeImmutable('2026-01-01T00:00:00Z');

        return new FinancialIdentity(null, sprintf('00000000-0000-4000-8000-%012d', $n), $org, 0, $d, $d);
    }

    private function commitment(EconomicNature $nature): FinancialCommitment
    {
        $category = new FinancialCategory($this->identity(1), 'Category', $nature);
        $event = new EconomicEvent($this->identity(2), 'Event', $nature, new Money('100'), new FinancialDate('2026-01-15'), $category, $this->identity(9)->publicId);

        return new FinancialCommitment($this->identity(3), $event, new Money('100'), new FinancialDate('2026-02-01'));
    }

    public static function natures(): array
    {
        return [[EconomicNature::Income, MovementDirection::In, 'receipt'], [EconomicNature::Cost, MovementDirection::Out, 'payment'], [EconomicNature::Expense, MovementDirection::Out, 'payment']];
    }

    #[DataProvider('natures')]
    public function test_realization_links_expected_and_effective_facts_without_changing_competence(EconomicNature $nature, MovementDirection $direction, string $origin): void
    {
        $c = $this->commitment($nature);
        $m = new FinancialMovement($this->identity(5), $this->identity(6)->publicId, $direction, new Money('40'), new FinancialDate('2026-03-01'), $origin, $this->identity(4)->publicId, $this->identity(9)->publicId);
        $r = new FinancialRealization($this->identity(4), $c, $m);
        $this->assertSame('2026-01-15', $r->commitment->event->competenceDate->value);
        $this->assertSame('2026-03-01', $r->movement->effectiveDate->value);
        $this->assertSame('40.00', $r->movement->amount->amount);
    }

    public static function invalidRelations(): array
    {
        return [['direction'], ['organization'], ['source']];
    }

    #[DataProvider('invalidRelations')]
    public function test_realization_rejects_incompatible_cash_relation(string $mode): void
    {
        $c = $this->commitment(EconomicNature::Income);
        $m = new FinancialMovement($this->identity(5, $mode === 'organization' ? 2 : 1), $this->identity(6)->publicId, $mode === 'direction' ? MovementDirection::Out : MovementDirection::In, new Money('40'), new FinancialDate('2026-03-01'), 'receipt', $this->identity($mode === 'source' ? 8 : 4)->publicId, $this->identity(9)->publicId);
        $this->expectException(InvalidFinancialData::class);
        new FinancialRealization($this->identity(4), $c, $m);
    }

    public static function invalidTransfers(): array
    {
        return [['same'], ['foreign'], ['zero']];
    }

    #[DataProvider('invalidTransfers')]
    public function test_transfer_requires_distinct_local_accounts_and_positive_exact_amount(string $mode): void
    {
        $a = new FinancialAccount($this->identity(6), 'A', AccountType::Cash);
        $b = $mode === 'same' ? $a : new FinancialAccount($this->identity(7, $mode === 'foreign' ? 2 : 1), 'B', AccountType::Bank);
        $this->expectException(InvalidFinancialData::class);
        new FinancialTransfer($this->identity(8), $a, $b, new Money($mode === 'zero' ? '0' : '10'), new FinancialDate('2026-03-01'), $this->identity(9)->publicId);
    }
}
