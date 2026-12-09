<?php

namespace App\SharedKernel\Domain;

/** Exact signed scale-2 arithmetic for read models; no currency conversion or float. */
final readonly class DecimalAmount
{
    public string $amount;

    private string $minor;

    private bool $negative;

    public function __construct(string $amount)
    {
        if (! preg_match('/^(-?)(0|[1-9][0-9]{0,99})(?:\.([0-9]{1,2}))?$/D', $amount, $m)) {
            throw new \InvalidArgumentException('An exact signed decimal is required.');
        }
        $minor = ltrim($m[2].str_pad($m[3] ?? '', 2, '0'), '0');
        $this->minor = $minor === '' ? '0' : $minor;
        $this->negative = $m[1] === '-' && $this->minor !== '0';
        $p = str_pad($this->minor, 3, '0', STR_PAD_LEFT);
        $this->amount = ($this->negative ? '-' : '').substr($p, 0, -2).'.'.substr($p, -2);
    }

    public function plus(self $other): self
    {
        if ($this->negative === $other->negative) {
            return self::fromMinor(self::add($this->minor, $other->minor), $this->negative);
        }
        $cmp = self::compare($this->minor, $other->minor);
        if ($cmp === 0) {
            return new self('0');
        }

        return $cmp > 0 ? self::fromMinor(self::subtract($this->minor, $other->minor), $this->negative) : self::fromMinor(self::subtract($other->minor, $this->minor), $other->negative);
    }

    public function minus(self $other): self
    {
        return $this->plus(new self(($other->negative ? '' : '-').ltrim($other->amount, '-')));
    }

    public function isZero(): bool
    {
        return $this->minor === '0';
    }

    public function isPositive(): bool
    {
        return ! $this->negative && ! $this->isZero();
    }

    private static function fromMinor(string $minor, bool $negative): self
    {
        $p = str_pad($minor, 3, '0', STR_PAD_LEFT);

        return new self(($negative ? '-' : '').substr($p, 0, -2).'.'.substr($p, -2));
    }

    private static function compare(string $a, string $b): int
    {
        return strlen($a) === strlen($b) ? strcmp($a, $b) : strlen($a) <=> strlen($b);
    }

    private static function add(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $carry = 0;
        for ($i = 0; $i < max(strlen($a), strlen($b)); $i++) {
            $v = (int) ($a[$i] ?? 0) + (int) ($b[$i] ?? 0) + $carry;
            $out = ($v % 10).$out;
            $carry = intdiv($v, 10);
        }

        return ($carry ? (string) $carry : '').$out;
    }

    private static function subtract(string $a, string $b): string
    {
        $a = strrev($a);
        $b = strrev($b);
        $out = '';
        $borrow = 0;
        for ($i = 0; $i < strlen($a); $i++) {
            $v = (int) $a[$i] - (int) ($b[$i] ?? 0) - $borrow;
            $borrow = $v < 0 ? 1 : 0;
            $out = (($v + 10) % 10).$out;
        }

        return ltrim($out, '0') ?: '0';
    }
}
