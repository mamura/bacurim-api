<?php

namespace App\Modules\Reporting\Domain;

use App\SharedKernel\Domain\DecimalAmount;

final class FinancialReportCalculator
{
    /** @param list<array<string,mixed>> $events
     * @return array<string,mixed> */
    public function accrual(array $events): array
    {
        $totals = ['income' => new DecimalAmount('0'), 'cost' => new DecimalAmount('0'), 'expense' => new DecimalAmount('0')];
        $groups = [];
        foreach ($events as $e) {
            $m = new DecimalAmount($e['amount']);
            $totals[$e['nature']] = $totals[$e['nature']]->plus($m);
            $key = $e['nature'].':'.$e['category_public_id'];
            $groups[$key] ??= ['category_public_id' => $e['category_public_id'], 'category_name' => $e['category_name'], 'nature' => $e['nature'], 'amount' => new DecimalAmount('0'), 'source_count' => 0];
            $groups[$key]['amount'] = $groups[$key]['amount']->plus($m);
            $groups[$key]['source_count']++;
        }
        ksort($groups);
        $composition = [];
        foreach ($groups as $g) {
            $value = $g['amount'];
            $g['amount'] = $value->amount;
            $g['result_contribution'] = $g['nature'] === 'income' ? $value->amount : (new DecimalAmount('0'))->minus($value)->amount;
            $composition[] = $g;
        }

        return ['income' => $events === [] ? null : $totals['income']->amount, 'cost' => $events === [] ? null : $totals['cost']->amount, 'expense' => $events === [] ? null : $totals['expense']->amount, 'result' => $events === [] ? null : $totals['income']->minus($totals['cost'])->minus($totals['expense'])->amount, 'composition' => $composition];
    }

    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed> */
    public function cash(array $snapshot): array
    {
        $zero = fn () => new DecimalAmount('0');
        $in = $zero();
        $out = $zero();
        $internalIn = $zero();
        $internalOut = $zero();
        $opening = $zero();
        $owner = $zero();
        foreach ($snapshot['movements'] as $m) {
            $v = new DecimalAmount($m['amount']);
            if ($m['origin'] === 'transfer') {
                if ($m['direction'] === 'in') {
                    $internalIn = $internalIn->plus($v);
                } else {
                    $internalOut = $internalOut->plus($v);
                }
            } elseif ($m['origin'] === 'opening') {
                $opening = $m['direction'] === 'in' ? $opening->plus($v) : $opening->minus($v);
            } else {
                if ($m['direction'] === 'in') {
                    $in = $in->plus($v);
                } else {
                    $out = $out->plus($v);
                }if ($m['origin'] === 'distribution') {
                    $owner = $owner->plus($v);
                } elseif ($m['origin'] === 'distribution_return') {
                    $owner = $owner->minus($v);
                }
            }
        }
        $initial = $zero();
        $final = $zero();
        $unknownInitial = [];
        $unknownFinal = [];
        foreach ($snapshot['accounts'] as $a) {
            if ($a['initial_balance'] === null) {
                $unknownInitial[] = $a['public_id'];
            } else {
                $initial = $initial->plus(new DecimalAmount($a['initial_balance']));
            }if ($a['closing_balance'] === null) {
                $unknownFinal[] = $a['public_id'];
            } else {
                $final = $final->plus(new DecimalAmount($a['closing_balance']));
            }
        }
        $hasAccounts = $snapshot['accounts'] !== [];
        $valid = $hasAccounts && $unknownInitial === [] && $unknownFinal === [];

        return ['initial_balance' => $hasAccounts && $unknownInitial === [] ? $initial->amount : null, 'final_balance' => $hasAccounts && $unknownFinal === [] ? $final->amount : null, 'known_initial_balance' => $hasAccounts ? $initial->amount : null, 'known_final_balance' => $hasAccounts ? $final->amount : null, 'external_inflows' => $hasAccounts ? $in->amount : null, 'external_outflows' => $hasAccounts ? $out->amount : null, 'net_external' => $hasAccounts ? $in->minus($out)->amount : null, 'internal_inflows' => $hasAccounts ? $internalIn->amount : null, 'internal_outflows' => $hasAccounts ? $internalOut->amount : null, 'internal_net' => $hasAccounts ? $internalIn->minus($internalOut)->amount : null, 'opening_adjustments' => $hasAccounts ? $opening->amount : null, 'owner_distributions' => $hasAccounts ? $owner->amount : null, 'reconciled' => $valid ? $initial->plus($in)->minus($out)->plus($internalIn)->minus($internalOut)->plus($opening)->amount === $final->amount : null, 'unknown_initial_accounts' => $unknownInitial, 'unknown_final_accounts' => $unknownFinal];
    }
}
