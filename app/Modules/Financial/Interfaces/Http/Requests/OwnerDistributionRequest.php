<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class OwnerDistributionRequest extends FormRequest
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
        return ['idempotency_key' => ['required', 'uuid'], 'account_public_id' => ['required', 'uuid'], 'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'], 'effective_date' => ['required', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'recipient' => ['required', 'string', 'max:255'], 'reason' => ['required', 'string', 'max:255'], 'organization_id' => ['prohibited'], 'created_by' => ['prohibited'], 'currency' => ['sometimes', 'in:BRL']];
    }
}
