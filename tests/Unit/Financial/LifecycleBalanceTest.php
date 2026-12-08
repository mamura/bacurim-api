<?php

namespace Tests\Unit\Financial;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\ValueObjects\CommitmentBalance;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('security')]
class LifecycleBalanceTest extends TestCase
{
    public static function states(): array
    {
        return [['100', '0', false, 'pending', '100.00', 'overdue'], ['100', '40', false, 'partially_realized', '60.00', 'overdue'], ['100', '100', false, 'realized', '0.00', null], ['100', '40', true, 'cancelled', '0.00', null]];
    }

    #[DataProvider('states')]
    public function test_balance_and_temporal_state_are_independent(string $valid, string $realized, bool $cancelled, string $status, string $pending, ?string $temporal): void
    {
        $b = new CommitmentBalance(new Money($valid), new Money($realized), $cancelled);
        $this->assertSame($status, $b->status());
        $this->assertSame($pending, $b->pending()->amount);
        $this->assertSame($temporal, $b->temporalStatus(new FinancialDate('2026-01-01'), new FinancialDate('2026-01-02')));
    }

    public function test_realization_cannot_exceed_pending(): void
    {
        $this->expectException(InvalidFinancialData::class);
        (new CommitmentBalance(new Money('100'), new Money('40')))->requireRealization(new Money('60.01'));
    }

    public function test_adjustment_cannot_rewrite_recognized_amount(): void
    {
        $this->expectException(InvalidFinancialData::class);
        new CommitmentBalance(new Money('39.99'), new Money('40'));
    }

    public function test_multiple_exact_amounts_settle_without_rounding(): void
    {
        $b = new CommitmentBalance(new Money('0.30'), (new Money('0.10'))->plus(new Money('0.20')));
        $this->assertSame('realized', $b->status());
    }
}
