<?php

namespace App\Modules\Forecasting\Domain;

use App\SharedKernel\Domain\DecimalAmount;

final class ForecastCalculator
{
    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed> */
    public function project(string $reference, array $snapshot): array
    {
        $first = (new \DateTimeImmutable($reference))->modify('first day of this month');
        $base = new DecimalAmount('0');
        $unknown = [];
        $bases = [];
        foreach ($snapshot['accounts'] as $a) {
            if ($a['current_balance'] === null) {
                $unknown[] = $a['public_id'];
            } else {
                $base = $base->plus(new DecimalAmount($a['current_balance']));
            }$bases[] = ['account_public_id' => $a['public_id'], 'opening_public_id' => $a['opening_public_id'], 'opening_date' => $a['opening_date'], 'balance' => $a['current_balance']];
        }
        $known = $snapshot['accounts'] !== [] && $unknown === [];
        $running = $known ? $base : null;
        $sources = [...$snapshot['pending'], ...($snapshot['virtual_commitments'] ?? [])];
        foreach ($snapshot['movements'] as $m) {
            $sources[] = ['public_id' => $m['public_id'], 'event_public_id' => null, 'account_public_id' => $m['account_public_id'], 'description' => $m['origin'], 'nature' => $m['direction'] === 'in' ? 'receivable' : 'payable', 'pending_amount' => $m['amount'], 'due_date' => $m['effective_date'], 'source_kind' => 'posted_movement', 'origin' => $m['origin']];
        }
        $buckets = [];
        $kindCounts = ['commitment' => 0, 'recurrence_preview' => 0, 'posted_movement' => 0];
        foreach ($sources as $s) {
            $date = $s['due_date'] < $reference ? $reference : $s['due_date'];
            $month = substr($date, 0, 7);
            $s['overdue'] = $s['due_date'] < $reference;
            $buckets[$month][] = $s;
            $kindCounts[$s['source_kind']]++;
        }
        $months = [];
        $details = [];
        $reasons = [];
        if ($snapshot['accounts'] === []) {
            $reasons[] = 'no_accounts';
        }if ($unknown !== []) {
            $reasons[] = 'missing_opening_position';
        }if ($kindCounts['recurrence_preview'] > 0) {
            $reasons[] = 'unmaterialized_recurrence';
        }if ($kindCounts['posted_movement'] > 0) {
            $reasons[] = 'future_posted_cash_included';
        }
        for ($i = 0; $i < 12; $i++) {
            $start = $first->modify("+{$i} months");
            $month = $start->format('Y-m');
            $in = new DecimalAmount('0');
            $out = new DecimalAmount('0');
            $overIn = new DecimalAmount('0');
            $overOut = new DecimalAmount('0');
            $items = $buckets[$month] ?? [];
            usort($items, fn ($a, $b) => [$a['due_date'], $a['public_id'] ?? ($a['recurrence_public_id'].':'.$a['occurrence_date'])] <=> [$b['due_date'], $b['public_id'] ?? ($b['recurrence_public_id'].':'.$b['occurrence_date'])]);
            foreach ($items as $s) {
                $v = new DecimalAmount($s['pending_amount']);
                if ($s['nature'] === 'receivable') {
                    $in = $in->plus($v);
                    if ($s['overdue']) {
                        $overIn = $overIn->plus($v);
                    }
                } else {
                    $out = $out->plus($v);
                    if ($s['overdue']) {
                        $overOut = $overOut->plus($v);
                    }
                }
            }
            $opening = $running?->amount;
            $running = $running?->plus($in)->minus($out);
            $monthReasons = $reasons;
            if (! $overIn->isZero() || ! $overOut->isZero()) {
                $monthReasons[] = 'overdue_included_in_first_month';
            }
            $noData = $snapshot['accounts'] === [] && $sources === [];
            $months[] = ['month' => $month, 'from' => $i === 0 ? $reference : $start->format('Y-m-d'), 'through' => $start->format('Y-m-t'), 'opening_balance' => $opening, 'expected_inflows' => $noData ? null : $in->amount, 'expected_outflows' => $noData ? null : $out->amount, 'expected_net' => $noData ? null : $in->minus($out)->amount, 'closing_balance' => $running?->amount, 'overdue_inflows' => $noData ? null : $overIn->amount, 'overdue_outflows' => $noData ? null : $overOut->amount, 'source_count' => count($items), 'quality' => ['availability' => $noData ? 'no_data' : ($known ? 'available' : 'partial'), 'coverage' => 'known_records_only', 'reasons' => array_values(array_unique($monthReasons))]];
            $details[$month] = $items;
        }

        return ['reference_date' => $reference, 'currency' => 'BRL', 'horizon_months' => 12, 'initial_balance' => $known ? $base->amount : null, 'known_initial_balance' => $snapshot['accounts'] === [] ? null : $base->amount, 'opening_sources' => $bases, 'unknown_opening_accounts' => $unknown, 'source_counts' => $kindCounts, 'months' => $months, 'quality' => ['coverage' => 'known_records_only', 'reasons' => $reasons], '_sources' => $details];
    }
}
