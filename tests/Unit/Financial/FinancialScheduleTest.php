<?php

namespace Tests\Unit\Financial;

use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialSchedule;
use App\Modules\Financial\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('security')]
class FinancialScheduleTest extends TestCase
{
    public function test_month_end_never_drifts_and_remainder_is_exact(): void
    {
        $p = FinancialSchedule::split(new Money('1000'), 3, new FinancialDate('2028-01-31'));
        $this->assertSame(['333.33', '333.33', '333.34'], array_column($p, 'amount'));
        $this->assertSame(['2028-01-31', '2028-02-29', '2028-03-31'], array_column($p, 'due_date'));
    }

    public function test_old_anchor_jumps_to_reference_without_losing_schedule(): void
    {
        $dates = FinancialSchedule::occurrences(new FinancialDate('1970-01-01'), 'daily', 1, new FinancialDate('2026-12-01'), new FinancialDate('2026-12-31'));
        $this->assertCount(31, $dates);
        $this->assertSame('2026-12-01', $dates[0]);
    }
}
