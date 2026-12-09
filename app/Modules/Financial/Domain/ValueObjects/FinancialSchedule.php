<?php

namespace App\Modules\Financial\Domain\ValueObjects;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;

final class FinancialSchedule
{
    public static function monthly(FinancialDate $anchor, int $offset): FinancialDate
    {
        $a = new \DateTimeImmutable($anchor->value);
        $month = $a->modify('first day of this month')->modify("+{$offset} months");

        return new FinancialDate($month->format('Y-m-').str_pad((string) min((int) $a->format('d'), (int) $month->format('t')), 2, '0', STR_PAD_LEFT));
    }

    /**
     * @return list<array{amount:string,due_date:string}> */
    public static function split(Money $total, int $count, FinancialDate $first): array
    {
        if ($count < 2 || $count > 120 || $total->minor < $count) {
            throw new InvalidFinancialData('Use 2 to 120 positive installments.');
        }
        $base = intdiv($total->minor, $count);
        $parts = [];
        for ($i = 0; $i < $count; $i++) {
            $minor = $i === $count - 1 ? $total->minor - $base * ($count - 1) : $base;
            $parts[] = ['amount' => intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT), 'due_date' => self::monthly($first, $i)->value];
        }

        return $parts;
    }

    /** @param list<array{amount:string,due_date:string}> $parts */
    public static function validate(Money $total, array $parts): void
    {
        if (count($parts) < 2 || count($parts) > 120) {
            throw new InvalidFinancialData('Use 2 to 120 installments.');
        }$sum = new Money('0');
        foreach ($parts as $p) {
            $m = new Money($p['amount']);
            $m->requirePositive();
            new FinancialDate($p['due_date']);
            $sum = $sum->plus($m);
        }
        if ($sum->minor !== $total->minor) {
            throw new InvalidFinancialData('Installment total must match the economic amount exactly.');
        }
    }

    /**
     * @return list<string> */
    public static function occurrences(FinancialDate $anchor, string $frequency, int $interval, FinancialDate $from, FinancialDate $through): array
    {
        if (! in_array($frequency, ['daily', 'weekly', 'monthly', 'yearly'], true) || $interval < 1 || $interval > 12) {
            throw new InvalidFinancialData('Unsupported recurrence frequency or interval.');
        }
        $a = new \DateTimeImmutable($anchor->value);
        $dates = [];
        $f = new \DateTimeImmutable($from->value);
        $months = ((int) $f->format('Y') - (int) $a->format('Y')) * 12 + (int) $f->format('m') - (int) $a->format('m');
        $days = (int) $a->diff($f)->format('%r%a');
        $start = max(0, intdiv(in_array($frequency, ['monthly', 'yearly'], true) ? $months : $days, $interval * ($frequency === 'yearly' ? 12 : ($frequency === 'weekly' ? 7 : 1))) - 1);
        for ($n = 0; $n < 1000; $n++) {
            $i = $start + $n;
            $d = match ($frequency) {
                'monthly' => self::monthly($anchor, $i * $interval)->value,'yearly' => self::monthly($anchor, $i * $interval * 12)->value,'weekly' => $a->modify('+'.($i * $interval * 7).' days')->format('Y-m-d'),default => $a->modify('+'.($i * $interval).' days')->format('Y-m-d')
            };
            if ($d > $through->value) {
                return $dates;
            }if ($d >= $from->value) {
                $dates[] = $d;
                if (count($dates) > 500) {
                    throw new InvalidFinancialData('Recurrence window exceeds 500 occurrences.');
                }
            }
        }
        throw new InvalidFinancialData('Recurrence history exceeds supported window; advance the start explicitly.');
    }
}
