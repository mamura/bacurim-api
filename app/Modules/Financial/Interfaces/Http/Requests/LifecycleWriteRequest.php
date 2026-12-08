<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LifecycleWriteRequest extends FormRequest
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
        $action = $this->route()->getActionMethod();
        $date = ['regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'];

        return ['reason' => ['required', 'string', 'max:255'], 'idempotency_key' => ['required', 'uuid'], 'version' => [$action === 'reverse' ? 'prohibited' : 'required', 'integer', 'min:1'], 'valid_amount' => $action === 'adjust' ? ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'] : ['prohibited'], 'due_date' => $action === 'adjust' ? ['sometimes', 'required', ...$date] : ['prohibited'], 'effective_date' => $action === 'reverse' ? ['required', ...$date] : ['prohibited'], 'organization_id' => ['prohibited'], 'public_id' => ['prohibited'], 'created_by' => ['prohibited'], 'expected_amount' => ['prohibited'], 'realized_amount' => ['prohibited'], 'status' => ['prohibited']];
    }
}
