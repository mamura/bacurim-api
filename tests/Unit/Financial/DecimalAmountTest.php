<?php

namespace Tests\Unit\Financial;

use App\SharedKernel\Domain\DecimalAmount;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('security')]
class DecimalAmountTest extends TestCase
{
    public function test_signed_sums_beyond_native_integer_precision_are_exact(): void
    {
        $a = new DecimalAmount('9999999999999999.99');
        $this->assertSame('19999999999999999.98', $a->plus($a)->amount);
        $this->assertSame('-0.01', (new DecimalAmount('0.10'))->minus(new DecimalAmount('0.11'))->amount);
        $this->assertSame('0.00', $a->minus($a)->amount);
        $this->assertSame('100.00', (new DecimalAmount('-50'))->plus(new DecimalAmount('150'))->amount);
    }

    public function test_amount_never_accepts_exponents_or_implicit_rounding(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DecimalAmount('1.001');
    }
}
