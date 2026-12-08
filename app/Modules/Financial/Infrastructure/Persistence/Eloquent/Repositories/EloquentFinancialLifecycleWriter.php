<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Domain\Entities\FinancialRealization;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\Modules\Financial\Infrastructure\Persistence\LedgerFields;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class EloquentFinancialLifecycleWriter implements FinancialLifecycleWriter
{
    public function __construct(private FinancialStorage $storage) {}

    public function realize(TenantContext $context, FinancialRealization $realization, int $expectedVersion): array
    {
        $this->requireTransaction();
        $this->storage->assertScope($context, $realization->identity);

        return $this->storage->guard(fn () => DB::transaction(function () use ($context, $realization, $expectedVersion) {
            $c = DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $realization->commitment->identity->publicId)->lockForUpdate()->first();
            if ($c === null) {
                throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
            }
            if ((int) $c->version !== $expectedVersion) {
                $this->conflict('financial.concurrent_update', 'The commitment was changed by another operation.');
            }
            if ($c->cancelled_at !== null) {
                $this->conflict('financial.commitment_cancelled', 'The commitment is cancelled.');
            }
            $m = $realization->movement;
            $account = DB::table('financial_accounts')->where('organization_id', $context->organizationId)->where('public_id', $m->accountPublicId)->lockForUpdate()->first();
            if ($account === null) {
                throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
            }
            if ($account->status !== 'active') {
                $this->conflict('financial.account_inactive', 'An active account is required.');
            }
            if ($m->createdBy !== $context->actorPublicId) {
                throw new LogicException('Cash author must match the authorized actor.');
            }
            $now = $realization->identity->createdAt->format('Y-m-d H:i:s.uP');
            $row = ['public_id' => $realization->identity->publicId, 'organization_id' => $context->organizationId, 'commitment_public_id' => $c->public_id, 'movement_public_id' => $m->identity->publicId, 'amount' => $m->amount->amount, 'currency' => 'BRL', 'effective_date' => $m->effectiveDate->value, 'created_by' => $context->actorPublicId, 'created_at' => $now];
            DB::table('financial_realizations')->insert($row);
            DB::table('financial_movements')->insert(['public_id' => $m->identity->publicId, 'organization_id' => $context->organizationId, 'account_public_id' => $m->accountPublicId, 'direction' => $m->direction->value, 'amount' => $m->amount->amount, 'currency' => 'BRL', 'effective_date' => $m->effectiveDate->value, 'origin' => $m->origin, 'source_public_id' => $realization->identity->publicId, 'created_by' => $context->actorPublicId, 'created_at' => $now]);
            DB::table('financial_commitments')->where('organization_id', $context->organizationId)->where('public_id', $c->public_id)->update(['version' => $expectedVersion + 1, 'updated_at' => $now]);
            $event = DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $c->event_public_id)->lockForUpdate()->first() ?? throw new LogicException('Event missing.');
            if ($event->cancelled_at !== null) {
                $this->conflict('financial.commitment_cancelled', 'The economic event is cancelled.');
            }
            if ($event->locked_at === null) {
                DB::table('economic_events')->where('organization_id', $context->organizationId)->where('public_id', $event->public_id)->update(['locked_at' => $now, 'version' => (int) $event->version + 1, 'updated_at' => $now]);
                $this->storage->audit($context, 'event', (string) $event->public_id, (array) $event, [...(array) $event, 'locked_at' => $now, 'version' => (int) $event->version + 1], $realization->identity->createdAt);
            }
            $this->storage->audit($context, 'commitment', (string) $c->public_id, (array) $c, [...(array) $c, 'version' => $expectedVersion + 1], $realization->identity->createdAt);
            $this->storage->audit($context, 'realization', $realization->identity->publicId, null, LedgerFields::realization($row), $realization->identity->createdAt);

            return [...LedgerFields::realization($row), 'reversed' => false];
        }));
    }

    public function replay(TenantContext $context, string $key, string $fingerprint): ?array
    {
        $this->requireTransaction();
        FinancialText::uuid($key);
        $r = DB::table('financial_operations')->where('organization_id', $context->organizationId)->where('operation_key', strtolower($key))->first();
        if ($r === null) {
            return null;
        }
        if ($r->fingerprint !== $fingerprint || $r->actor_public_id !== $context->actorPublicId) {
            $this->conflict('financial.idempotency_conflict', 'Idempotency key was used for a different operation.');
        }

        return json_decode((string) $r->response, true, 512, JSON_THROW_ON_ERROR);
    }

    public function remember(TenantContext $context, string $key, string $fingerprint, array $response): void
    {
        $this->requireTransaction();
        FinancialText::uuid($key);
        DB::table('financial_operations')->insert(['organization_id' => $context->organizationId, 'operation_key' => strtolower($key), 'fingerprint' => $fingerprint, 'actor_public_id' => $context->actorPublicId, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now('UTC')]);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('An authorized financial transaction is required.');
        }
    }

    private function conflict(string $code, string $message): never
    {
        throw new ApplicationFailure(FailureKind::Conflict, $code, $message);
    }
}
