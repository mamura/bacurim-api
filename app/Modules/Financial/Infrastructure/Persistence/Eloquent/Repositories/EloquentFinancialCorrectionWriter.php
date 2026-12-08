<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCorrectionWriter;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\Modules\Financial\Infrastructure\Persistence\LedgerFields;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFinancialCorrectionWriter implements FinancialCorrectionWriter
{
    public function __construct(private FinancialStorage $storage, private FinancialCommitmentRepository $commitments, private FinancialClock $clock, private FinancialIds $ids) {}

    public function adjust(TenantContext $context, string $commitment, int $version, Money $validAmount, ?FinancialDate $dueDate, string $reason): array
    {
        return $this->storage->guard(function () use ($context, $commitment, $version, $validAmount, $dueDate, $reason) {
            $old = $this->commitment($context, $commitment, $version);
            $validAmount->requirePositive();
            $c = $this->commitments->find($context, $commitment) ?? $this->missing();
            if ($c->cancelled) {
                $this->conflict('financial.commitment_cancelled', 'The commitment is cancelled.');
            }
            if ($validAmount->minor < $c->balance()->realizedAmount->minor) {
                $this->conflict('financial.realized_floor', 'Valid amount cannot be lower than recognized realizations.');
            }
            $now = $this->clock->now();
            $changes = ['valid_amount' => $validAmount->amount, 'due_date' => ($dueDate === null ? $old['due_date'] : $dueDate->value), 'version' => $version + 1, 'updated_at' => $now->format('Y-m-d H:i:s.uP')];
            DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $commitment)->update($changes);
            $this->lockEvent($context, (string) $old['event_public_id']);
            $this->storage->audit($context, 'commitment', $commitment, $old, [...$old, ...$changes, 'reason' => FinancialText::name($reason), 'operation' => 'adjust'], $now);

            return $this->summary($context, $commitment);
        });
    }

    public function cancelCommitment(TenantContext $context, string $commitment, int $version, string $reason, bool $lockEvent = true): array
    {
        return $this->storage->guard(function () use ($context, $commitment, $version, $reason, $lockEvent) {
            $old = $this->commitment($context, $commitment, $version);
            if ($old['cancelled_at'] !== null) {
                $this->conflict('financial.commitment_cancelled', 'The commitment is already cancelled.');
            }
            $now = $this->clock->now();
            $changes = ['cancelled_at' => $now->format('Y-m-d H:i:s.uP'), 'version' => $version + 1, 'updated_at' => $now->format('Y-m-d H:i:s.uP')];
            DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $commitment)->update($changes);
            if ($lockEvent) {
                $this->lockEvent($context, (string) $old['event_public_id']);
            }
            $this->storage->audit($context, 'commitment', $commitment, $old, [...$old, ...$changes, 'reason' => FinancialText::name($reason), 'operation' => 'cancel'], $now);

            return $this->summary($context, $commitment);
        });
    }

    public function cancelEvent(TenantContext $context, string $event, int $version, string $reason): array
    {
        return $this->storage->guard(function () use ($context, $event, $version, $reason) {
            $this->requireTransaction();
            FinancialText::uuid($event);
            $old = DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $event)->lockForUpdate()->first() ?? $this->missing();
            if ((int) $old->version !== $version) {
                $this->conflict('financial.concurrent_update', 'The economic event was changed.');
            }
            if ($old->cancelled_at !== null) {
                $this->conflict('financial.event_cancelled', 'The economic event is already cancelled.');
            }
            $children = DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('event_public_id', $event)->orderBy('id')->get();
            foreach ($children as $child) {
                $c = $this->commitments->find($context, (string) $child->public_id) ?? $this->missing();
                if ($c->balance()->realizedAmount->minor > 0) {
                    $this->conflict('financial.realizations_require_reversal', 'Reverse recognized realizations before cancelling the economic event.');
                }
            }
            foreach ($children as $child) {
                if ($child->cancelled_at === null) {
                    $this->cancelCommitment($context, (string) $child->public_id, (int) $child->version, $reason, false);
                }
            }
            $now = $this->clock->now();
            $timestamp = $now->format('Y-m-d H:i:s.uP');
            DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $event)->update(['cancelled_at' => $timestamp, 'locked_at' => $old->locked_at ?? $timestamp, 'version' => $version + 1, 'updated_at' => $timestamp]);
            $this->storage->audit($context, 'event', $event, (array) $old, [...(array) $old, 'cancelled_at' => $timestamp, 'version' => $version + 1, 'reason' => FinancialText::name($reason), 'operation' => 'cancel'], $now);

            return ['public_id' => $event, 'status' => 'cancelled', 'version' => $version + 1];
        });
    }

    public function reverse(TenantContext $context, string $movement, FinancialDate $date, string $reason): array
    {
        return $this->storage->guard(function () use ($context, $movement, $date, $reason) {
            $this->requireTransaction();
            FinancialText::uuid($movement);
            $reason = FinancialText::name($reason);
            $old = DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('public_id', $movement)->lockForUpdate()->first() ?? $this->missing();
            if (! in_array($old->origin, ['receipt', 'payment'], true)) {
                $this->conflict('financial.reversal_origin', 'Only payment or receipt movements support this reversal operation.');
            }
            if (DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('reverses_public_id', $movement)->exists()) {
                $this->conflict('financial.already_reversed', 'The movement has already been reversed.');
            }
            $r = DB::table('financial_realizations')->where('organization_id', $context->organizationId)->where('movement_public_id', $movement)->first() ?? $this->missing();
            $c = $this->commitment($context, (string) $r->commitment_public_id, null);
            $now = $this->clock->now();
            $id = $this->ids->generate();
            $row = ['organization_id' => $context->organizationId, 'public_id' => $id, 'account_public_id' => $old->account_public_id, 'amount' => $old->amount, 'currency' => 'BRL', 'direction' => $old->direction === 'in' ? 'out' : 'in', 'effective_date' => $date->value, 'origin' => 'reversal', 'source_public_id' => $id, 'reverses_public_id' => $movement, 'reason' => $reason, 'created_by' => $context->actorPublicId, 'created_at' => $now->format('Y-m-d H:i:s.uP')];
            DB::table('financial_movements')->insert($row);
            DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $r->commitment_public_id)->update(['version' => (int) $c['version'] + 1, 'updated_at' => $now->format('Y-m-d H:i:s.uP')]);
            $this->storage->audit($context, 'movement', $id, null, LedgerFields::movement($row), $now);
            $this->storage->audit($context, 'commitment', (string) $r->commitment_public_id, $c, [...$c, 'version' => (int) $c['version'] + 1, 'reason' => $reason, 'operation' => 'reverse', 'movement_public_id' => $id], $now);

            return [...LedgerFields::movement($row), 'commitment' => $this->summary($context, (string) $r->commitment_public_id)];
        });
    }

    public function history(TenantContext $context, string $type, string $publicId, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed([], ['created_at']);
        $q = DB::table('financial_revisions')->where('organization_id', $context->organizationId)->where('resource_type', $type)->where('resource_public_id', $publicId);
        $total = (clone $q)->count();
        $items = $q->orderBy('occurred_at', str_starts_with($query->sort, '-') ? 'desc' : 'asc')->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(function ($r) {
            $fields = ['public_id', 'description', 'nature', 'amount', 'expected_amount', 'valid_amount', 'due_date', 'version', 'locked_at', 'cancelled_at', 'reason', 'operation', 'movement_public_id'];
            $before = $r->before === null ? null : array_intersect_key(json_decode((string) $r->before, true, 512, JSON_THROW_ON_ERROR), array_flip($fields));
            $after = array_intersect_key(json_decode((string) $r->after, true, 512, JSON_THROW_ON_ERROR), array_flip($fields));

            return ['resource_public_id' => $r->resource_public_id, 'actor_public_id' => $r->actor_public_id, 'occurred_at' => (new \DateTimeImmutable((string) $r->occurred_at))->format('Y-m-d\TH:i:s.u\Z'), 'before' => $before, 'after' => $after];
        })->all();

        return new FinancialPage($items, $total);
    }

    /** @return array<string,mixed> */
    private function commitment(TenantContext $context, string $id, ?int $version): array
    {
        $this->requireTransaction();
        FinancialText::uuid($id);
        $r = DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $id)->lockForUpdate()->first() ?? $this->missing();
        if ($version !== null && (int) $r->version !== $version) {
            $this->conflict('financial.concurrent_update', 'The commitment was changed.');
        }

        return (array) $r;
    }

    /** @return array<string,mixed> */
    private function summary(TenantContext $context, string $id): array
    {
        $c = $this->commitments->find($context, $id) ?? $this->missing();

        return ['public_id' => $id, 'version' => $c->identity->version, 'status' => $c->balance()->status(), 'expected_amount' => $c->expectedAmount->amount, 'valid_amount' => $c->balance()->validAmount->amount, 'realized_amount' => $c->balance()->realizedAmount->amount, 'pending_amount' => $c->pendingAmount()->amount, 'due_date' => $c->dueDate->value];
    }

    private function lockEvent(TenantContext $context, string $id): void
    {
        $r = DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $id)->lockForUpdate()->first() ?? $this->missing();
        if ($r->locked_at === null) {
            $now = $this->clock->now();
            $changes = ['locked_at' => $now->format('Y-m-d H:i:s.uP'), 'version' => (int) $r->version + 1, 'updated_at' => $now->format('Y-m-d H:i:s.uP')];
            DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $id)->update($changes);
            $this->storage->audit($context, 'event', $id, (array) $r, [...(array) $r, ...$changes], $now);
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Authorized transaction required.');
        }
    }

    private function missing(): never
    {
        throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
    }

    private function conflict(string $code, string $message): never
    {
        throw new ApplicationFailure(FailureKind::Conflict, $code, $message);
    }
}
