<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialFactStore;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class EloquentFinancialFactStore implements FinancialFactStore
{
    public function snapshot(TenantContext $context, string $from, string $through, string $referenceDate, array $filters, bool $forecast): array
    {
        $org = $context->organizationId;
        $events = DB::table('economic_events as e')->join('financial_categories as k', function ($j) {
            $j->on('k.organization_id', '=', 'e.organization_id')->on('k.public_id', '=', 'e.category_public_id');
        })->leftJoin('financial_import_sources as s', function ($j) {
            $j->on('s.organization_id', '=', 'e.organization_id')->on('s.event_public_id', '=', 'e.public_id');
        })->leftJoin('financial_recurrence_occurrences as o', function ($j) {
            $j->on('o.organization_id', '=', 'e.organization_id')->on('o.event_public_id', '=', 'e.public_id');
        })->where('e.organization_id', $org)->whereNull('e.cancelled_at')->whereBetween('e.competence_date', [$from, $through]);
        if (isset($filters['category_public_id'])) {
            $events->where('e.category_public_id', $filters['category_public_id']);
        }if (isset($filters['nature'])) {
            $events->where('e.nature', $filters['nature']);
        }
        $economic = $forecast ? [] : $events->orderBy('e.competence_date')->orderBy('e.id')->limit(20001)->get(['e.public_id', 'e.description', 'e.nature', 'e.amount', 'e.currency', 'e.competence_date', 'e.category_public_id', 'k.name as category_name', 'e.origin', 's.batch_public_id', 's.row_public_id', 'o.recurrence_public_id', 'o.occurrence_date'])->map(fn ($r) => (array) $r)->all();
        $mq = DB::table('financial_movements as m')->where('m.organization_id', $org)->whereBetween('m.effective_date', [$from, $through]);
        if (isset($filters['account_public_id'])) {
            $mq->where('m.account_public_id', $filters['account_public_id']);
        }
        if ($forecast) {
            $mq->where('m.effective_date', '>', $referenceDate)->whereNotIn('m.origin', ['transfer', 'opening']);
        }
        $movements = $mq->where(function ($q) use ($from) {
            $q->where('m.origin', '<>', 'opening')->orWhere('m.effective_date', '>', $from);
        })->orderBy('m.effective_date')->orderBy('m.id')->limit(20001)->get(['m.public_id', 'm.account_public_id', 'm.direction', 'm.amount', 'm.currency', 'm.effective_date', 'm.origin', 'm.source_public_id', 'm.reverses_public_id', 'm.reason'])->map(fn ($r) => (array) $r)->all();
        $aq = DB::table('financial_accounts as a')->leftJoin('financial_account_openings as o', function ($j) {
            $j->on('o.organization_id', '=', 'a.organization_id')->on('o.account_public_id', '=', 'a.public_id');
        })->where('a.organization_id', $org);
        if (isset($filters['account_public_id'])) {
            $aq->where('a.public_id', $filters['account_public_id']);
        }
        $accounts = $aq->orderBy('a.id')->limit(20001)->get(['a.public_id', 'a.name', 'a.status', 'o.public_id as opening_public_id', 'o.effective_date as opening_date', 'o.amount as opening_amount', 'o.direction as opening_direction'])->map(fn ($r) => (array) $r)->all();
        $signed = "CASE WHEN direction='in' THEN amount ELSE -amount END";
        $positions = DB::table('financial_movements')->where('organization_id', $org)->where('effective_date', '<=', max($through, $referenceDate))->groupBy('account_public_id')->select('account_public_id')->selectRaw("COALESCE(SUM(CASE WHEN effective_date<? OR (origin='opening' AND effective_date=?) THEN {$signed} ELSE 0 END),0)::text AS initial", [$from, $from])->selectRaw("COALESCE(SUM(CASE WHEN effective_date<=? THEN {$signed} ELSE 0 END),0)::text AS closing", [$through])->selectRaw("COALESCE(SUM(CASE WHEN effective_date<=? THEN {$signed} ELSE 0 END),0)::text AS current", [$referenceDate])->get()->keyBy('account_public_id');
        foreach ($accounts as &$a) {
            $p = $positions[$a['public_id']] ?? null;
            $a['initial_balance'] = $a['opening_date'] !== null && $a['opening_date'] <= $from ? $this->decimal($p?->initial) : null;
            $a['closing_balance'] = $a['opening_date'] !== null && $a['opening_date'] <= $through ? $this->decimal($p?->closing) : null;
            $a['current_balance'] = $a['opening_date'] !== null && $a['opening_date'] <= $referenceDate ? $this->decimal($p?->current) : null;
        }unset($a);
        $pending = [];
        $rules = [];
        $occurrences = [];
        if ($forecast) {
            $remaining = '(COALESCE(c.valid_amount,c.expected_amount)-COALESCE((SELECT SUM(r.amount) FROM financial_realizations r WHERE r.organization_id=c.organization_id AND r.commitment_public_id=c.public_id AND NOT EXISTS(SELECT 1 FROM financial_movements v WHERE v.organization_id=r.organization_id AND v.reverses_public_id=r.movement_public_id)),0))';
            $pending = DB::table('financial_commitments as c')->join('economic_events as e', function ($j) {
                $j->on('e.organization_id', '=', 'c.organization_id')->on('e.public_id', '=', 'c.event_public_id');
            })->where('c.organization_id', $org)->whereNull('c.cancelled_at')->whereNull('e.cancelled_at')->where('c.due_date', '<=', $through)->whereRaw($remaining.'>0')->orderBy('c.due_date')->orderBy('c.id')->limit(20001)->select(['c.public_id', 'c.event_public_id', 'c.nature', 'c.due_date', 'c.expected_amount', 'e.description', 'e.category_public_id', 'e.origin'])->selectRaw($remaining.'::text AS pending_amount')->get()->map(fn ($r) => [...(array) $r, 'source_kind' => 'commitment'])->all();
            $rules = DB::table('financial_recurrences')->where('organization_id', $org)->where('status', 'active')->limit(20001)->get(['public_id', 'starts_on', 'frequency', 'interval', 'template'])->map(fn ($r) => [...(array) $r, 'template' => json_decode((string) $r->template, true, 512, JSON_THROW_ON_ERROR)])->all();
            $lookback = (new \DateTimeImmutable($from))->modify('-366 days')->format('Y-m-d');
            $occurrences = DB::table('financial_recurrence_occurrences')->where('organization_id', $org)->whereBetween('occurrence_date', [$lookback, $through])->limit(20001)->get(['recurrence_public_id', 'occurrence_date'])->map(fn ($r) => (array) $r)->all();
        }
        foreach ([$economic, $movements, $accounts, $pending, $rules, $occurrences] as $set) {
            if (count($set) > 20000) {
                throw new ApplicationFailure(FailureKind::Validation, 'financial.read_limit', 'Narrow the period; more than 20000 sources are not supported per read.');
            }
        }

        return ['economic_events' => $economic, 'movements' => $movements, 'accounts' => $accounts, 'pending' => $pending, 'recurrence_rules' => $rules, 'recurrence_occurrences' => $occurrences, 'reference_date' => $referenceDate];
    }

    private function decimal(mixed $value): string
    {
        $v = $value === null ? '0.00' : (string) $value;

        return str_contains($v, '.') ? $v : $v.'.00';
    }
}
