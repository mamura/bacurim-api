<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

use App\Modules\Financial\Domain\EconomicNature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ImmediateEventWriteRequest extends FormRequest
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
        return ['description' => ['required', 'string', 'max:255'], 'nature' => ['required', Rule::enum(EconomicNature::class)], 'amount' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'], 'currency' => ['sometimes', 'in:BRL'], 'competence_date' => ['required', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'category_public_id' => ['required', 'uuid'], 'commitment' => ['required', 'array:due_date,expected_amount'], 'commitment.due_date' => ['required', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'commitment.expected_amount' => ['sometimes', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'], 'settlement' => ['required', 'array:account_public_id,effective_date'], 'settlement.account_public_id' => ['required', 'uuid'], 'settlement.effective_date' => ['required', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'idempotency_key' => ['required', 'uuid'], 'organization_id' => ['prohibited'], 'created_by' => ['prohibited']];
    }
}
