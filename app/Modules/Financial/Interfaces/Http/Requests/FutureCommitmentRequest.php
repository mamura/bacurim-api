<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class FutureCommitmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string,mixed> */
    public function rules(): array
    {
        $action = $this->route()->getActionMethod();
        $date = ['regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'];
        $money = ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,15})(?:\.[0-9]{1,2})?$/D'];
        $rules = ['idempotency_key' => ['required', 'uuid'], 'organization_id' => ['prohibited'], 'created_by' => ['prohibited']];
        if (in_array($action, ['schedule', 'changeSchedule', 'changeRecurrence', 'terminate'], true)) {
            $rules['version'] = $action === 'changeSchedule' ? ['prohibited'] : ['required', 'integer', 'min:1'];
        }
        if ($action === 'schedule') {
            $rules += ['parts' => ['required_without:count', 'array', 'min:2', 'max:120'], 'parts.*' => ['array:amount,due_date'], 'parts.*.amount' => $money, 'parts.*.due_date' => ['required', ...$date], 'count' => ['required_without:parts', 'integer', 'min:2', 'max:120', 'prohibits:parts'], 'first_due_date' => ['required_with:count', ...$date]];
        }
        if ($action === 'changeSchedule') {
            $rules += ['parts' => ['required', 'array', 'min:1', 'max:120'], 'parts.*' => ['array:commitment_public_id,version,valid_amount,due_date'], 'parts.*.commitment_public_id' => ['required', 'uuid', 'distinct'], 'parts.*.version' => ['required', 'integer', 'min:1'], 'parts.*.valid_amount' => $money, 'parts.*.due_date' => ['sometimes', ...$date], 'reason' => ['required', 'string', 'max:255']];
        }
        if (in_array($action, ['createRecurrence', 'changeRecurrence'], true)) {
            $rules += ['template' => ['required', 'array:description,nature,amount,category_public_id,due_days'], 'template.description' => ['required', 'string', 'max:255'], 'template.nature' => ['required', 'in:income,cost,expense'], 'template.amount' => $money, 'template.category_public_id' => ['required', 'uuid'], 'template.due_days' => ['required', 'integer', 'min:0', 'max:366']];
            if ($action === 'createRecurrence') {
                $rules += ['starts_on' => ['required', ...$date], 'frequency' => ['required', 'in:daily,weekly,monthly,yearly'], 'interval' => ['required', 'integer', 'min:1', 'max:12']];
            } else {
                $rules += ['from_date' => ['required', ...$date], 'reason' => ['required', 'string', 'max:255']];
            }
        }

        return $rules;
    }
}
