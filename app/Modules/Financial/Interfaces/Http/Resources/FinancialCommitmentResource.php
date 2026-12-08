<?php

namespace App\Modules\Financial\Interfaces\Http\Resources;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Domain\Entities\FinancialCommitment;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class FinancialCommitmentResource extends JsonResource
{
    public function __construct(private readonly FinancialCommitment $commitment)
    {
        parent::__construct($commitment);
    }

    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return self::fields($this->commitment, self::reference($request));
    }

    public static function reference(Request $request): FinancialDate
    {
        $context = $request->attributes->get(TenantContext::class);
        if (! $context instanceof TenantContext) {
            throw new \LogicException('Tenant context required.');
        }

        return app(FinancialCalendar::class)->today($context);
    }

    /** @return array<string,mixed> */
    public static function fields(FinancialCommitment $c, FinancialDate $reference): array
    {
        return ['public_id' => $c->identity->publicId, 'event_public_id' => $c->event->identity->publicId, 'nature' => $c->nature->value, 'expected_amount' => $c->expectedAmount->amount, 'pending_amount' => $c->pendingAmount()->amount, 'currency' => $c->expectedAmount->currency, 'due_date' => $c->dueDate->value, 'valid_amount' => $c->balance()->validAmount->amount, 'realized_amount' => $c->balance()->realizedAmount->amount, 'status' => $c->balance()->status(), 'temporal_status' => $c->temporalStatus($reference), 'reference_date' => $reference->value, 'version' => $c->identity->version, 'created_at' => $c->identity->createdAt->format('Y-m-d\TH:i:s.u\Z'), 'updated_at' => $c->identity->updatedAt->format('Y-m-d\TH:i:s.u\Z')];
    }
}
