<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

use App\Modules\Financial\Domain\MovementDirection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class FinancialCashWriteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $opening = $this->route()->getActionMethod() === 'opening';

        return ['idempotency_key' => ['required', 'uuid'], 'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'], 'effective_date' => ['required', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'source_account_public_id' => $opening ? ['prohibited'] : ['required', 'uuid'], 'destination_account_public_id' => $opening ? ['prohibited'] : ['required', 'uuid', 'different:source_account_public_id'], 'direction' => $opening ? ['required', Rule::enum(MovementDirection::class)] : ['prohibited'], 'reason' => $opening ? ['required', 'string', 'max:255'] : ['prohibited'], 'currency' => ['sometimes', 'in:BRL'], 'organization_id' => ['prohibited'], 'public_id' => ['prohibited'], 'created_by' => ['prohibited']];
    }
}
