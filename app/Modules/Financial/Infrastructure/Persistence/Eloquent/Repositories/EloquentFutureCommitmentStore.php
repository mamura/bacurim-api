<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FutureCommitmentStore;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialSchedule;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFutureCommitmentStore implements FutureCommitmentStore
{
    public function __construct(private FinancialStorage $storage, private FinancialClock $clock, private FinancialIds $ids) {}

    public function createSchedule(TenantContext $context, string $event, int $version, array $parts): array
    {
        return $this->storage->guard(function () use ($context, $event, $version, $parts) {
            FinancialText::uuid($event);
            $old = DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $event)->lockForUpdate()->first() ?? $this->missing();
            if ((int) $old->version !== $version) {
                $this->conflict('financial.concurrent_update');
            }
            if ($old->locked_at !== null || $old->cancelled_at !== null || DB::table('financial_installment_schedules')->where('organization_id', $context->organizationId)->where('event_public_id', $event)->exists()) {
                $this->conflict('financial.installment_history');
            }
            FinancialSchedule::validate(new Money((string) $old->amount), $parts);
            $children = DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('event_public_id', $event)->lockForUpdate()->get();
            if ($children->count() !== 1) {
                $this->conflict('financial.commitment_structure');
            }
            $first = $children->first();
            $now = $this->clock->now();
            $timestamp = $now->format('Y-m-d H:i:s.uP');
            $id = $this->ids->generate();
            DB::table('financial_installment_schedules')->insert(['organization_id' => $context->organizationId, 'public_id' => $id, 'event_public_id' => $event, 'created_by' => $context->actorPublicId, 'created_at' => $timestamp]);
            foreach ($parts as $i => $part) {
                $childId = $i === 0 ? (string) $first->public_id : $this->ids->generate();
                $row = ['organization_id' => $context->organizationId, 'public_id' => $childId, 'event_public_id' => $event, 'nature' => $first->nature, 'expected_amount' => (new Money($part['amount']))->amount, 'currency' => 'BRL', 'due_date' => $part['due_date'], 'status' => 'pending', 'version' => $i === 0 ? (int) $first->version + 1 : 1, 'updated_at' => $timestamp];
                if ($i === 0) {
                    DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $childId)->update($row);
                } else {
                    DB::table('financial_commitments')->insert([...$row, 'created_at' => $timestamp]);
                }
                DB::table('financial_installment_items')->insert(['organization_id' => $context->organizationId, 'schedule_public_id' => $id, 'commitment_public_id' => $childId, 'sequence' => $i + 1, 'original_amount' => $row['expected_amount'], 'original_due_date' => $part['due_date']]);
                $this->storage->audit($context, 'commitment', $childId, $i === 0 ? (array) $first : null, [...$row, 'schedule_public_id' => $id, 'sequence' => $i + 1], $now);
            }
            DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $event)->update(['version' => $version + 1, 'updated_at' => $timestamp]);
            $this->storage->audit($context, 'event', $event, (array) $old, [...(array) $old, 'version' => $version + 1, 'schedule_public_id' => $id], $now);

            return $this->schedule($context, $id) ?? $this->missing();
        });
    }

    public function schedule(TenantContext $context, string $id): ?array
    {
        FinancialText::uuid($id);
        $r = DB::table('financial_installment_schedules')->where('organization_id', $context->organizationId)->where('public_id', $id)->first();
        if ($r === null) {
            return null;
        }
        $parts = DB::table('financial_installment_items as i')->join('financial_commitments as c', function ($j) {
            $j->on('c.organization_id', '=', 'i.organization_id')->on('c.public_id', '=', 'i.commitment_public_id');
        })->where('i.organization_id', $context->organizationId)->where('i.schedule_public_id', $id)->orderBy('i.sequence')->select(['i.sequence', 'i.commitment_public_id', 'i.original_amount', 'i.original_due_date', 'c.expected_amount', 'c.due_date', 'c.version', 'c.valid_amount', 'c.cancelled_at'])->get()->map(function ($p) use ($context) {
            return [...(array) $p, 'has_realizations' => DB::table('financial_realizations')->where('organization_id', $context->organizationId)->where('commitment_public_id', $p->commitment_public_id)->exists()];
        })->all();

        return ['public_id' => $r->public_id, 'event_public_id' => $r->event_public_id, 'created_by' => $r->created_by, 'parts' => $parts];
    }

    public function createRule(TenantContext $context, array $data): array
    {
        $now = $this->clock->now();
        $id = $this->ids->generate();
        DB::table('financial_recurrences')->insert(['organization_id' => $context->organizationId, 'organization_public_id' => $context->organizationPublicId, 'public_id' => $id, 'created_by' => $context->actorPublicId, 'template' => json_encode($data['template'], JSON_THROW_ON_ERROR), 'starts_on' => $data['starts_on'], 'frequency' => $data['frequency'], 'interval' => $data['interval'], 'status' => 'active', 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $result = $this->rule($context, $id) ?? $this->missing();
        $this->storage->audit($context, 'recurrence', $id, null, $result, $now);

        return $result;
    }

    public function rule(TenantContext $context, string $id): ?array
    {
        FinancialText::uuid($id);
        $r = DB::table('financial_recurrences')->where('organization_id', $context->organizationId)->where('public_id', $id)->first();

        return $r === null ? null : $this->ruleFields((array) $r);
    }

    public function rules(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed([], ['created_at']);
        $q = DB::table('financial_recurrences')->where('organization_id', $context->organizationId);
        $total = (clone $q)->count();

        return new FinancialPage($q->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(fn ($r) => $this->ruleFields((array) $r))->all(), $total);
    }

    public function changeRule(TenantContext $context, string $id, int $version, array $template, string $status): array
    {
        $old = $this->rule($context, $id) ?? $this->missing();
        if ($old['version'] !== $version) {
            $this->conflict('financial.concurrent_update');
        }if ($old['status'] !== 'active') {
            $this->conflict('financial.recurrence_terminated');
        }
        $now = $this->clock->now();
        DB::table('financial_recurrences')->where('organization_id', $context->organizationId)->where('public_id', $id)->where('version', $version)->update(['template' => json_encode($template, JSON_THROW_ON_ERROR), 'status' => $status, 'version' => $version + 1, 'updated_at' => $now]);
        $result = [...$old, 'template' => $template, 'status' => $status, 'version' => $version + 1];
        $this->storage->audit($context, 'recurrence', $id, $old, $result, $now);

        return $result;
    }

    public function occurrences(TenantContext $context, string $id): array
    {
        return DB::table('financial_recurrence_occurrences')->where('organization_id', $context->organizationId)->where('recurrence_public_id', $id)->orderBy('occurrence_date')->get(['occurrence_date', 'event_public_id'])->map(fn ($r) => (array) $r)->all();
    }

    public function link(TenantContext $context, string $id, string $date, string $event): void
    {
        DB::table('financial_recurrence_occurrences')->insert(['organization_id' => $context->organizationId, 'recurrence_public_id' => $id, 'occurrence_date' => $date, 'event_public_id' => $event]);
    }

    /** @param array<string,mixed> $r
     * @return array<string,mixed> */
    private function ruleFields(array $r): array
    {
        return ['public_id' => (string) $r['public_id'], 'template' => json_decode((string) $r['template'], true, 512, JSON_THROW_ON_ERROR), 'starts_on' => (string) $r['starts_on'], 'frequency' => (string) $r['frequency'], 'interval' => (int) $r['interval'], 'status' => (string) $r['status'], 'version' => (int) $r['version'], 'created_by' => (string) $r['created_by']];
    }

    private function missing(): never
    {
        throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
    }

    private function conflict(string $code): never
    {
        throw new ApplicationFailure(FailureKind::Conflict, $code, 'The financial structure cannot be changed in its current state.');
    }
}
