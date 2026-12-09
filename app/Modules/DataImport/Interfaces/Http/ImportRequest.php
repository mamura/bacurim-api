<?php

namespace App\Modules\DataImport\Interfaces\Http;

use Illuminate\Foundation\Http\FormRequest;

final class ImportRequest extends FormRequest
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
        $r = ['idempotency_key' => ['required', 'uuid'], 'organization_id' => ['prohibited'], 'created_by' => ['prohibited']];
        if ($action === 'upload') {
            $r['file'] = ['required', 'file', 'max:512', 'extensions:csv,xlsx'];

            return $r;
        }
        $r['version'] = ['required', 'integer', 'min:1'];
        $fields = 'description,nature,amount,competence_date,due_date,category_public_id,account_public_id,effective_date,currency';
        if ($action === 'map') {
            $r += ['mapping' => ['required', 'array:columns,defaults,date_format,amount_format,category_map,account_map'], 'mapping.columns' => ['required', 'array:'.$fields], 'mapping.columns.*' => ['required', 'string', 'max:120'], 'mapping.defaults' => ['sometimes', 'array:'.$fields], 'mapping.defaults.*' => ['string', 'max:255'], 'mapping.date_format' => ['required', 'in:Y-m-d,d/m/Y,excel'], 'mapping.amount_format' => ['required', 'in:decimal_dot,decimal_comma'], 'mapping.category_map' => ['sometimes', 'array', 'max:1000'], 'mapping.category_map.*' => ['uuid'], 'mapping.account_map' => ['sometimes', 'array', 'max:1000'], 'mapping.account_map.*' => ['uuid']];
        }
        if ($action === 'review') {
            $r += ['candidate' => ['required', 'array:'.$fields], 'candidate.*' => ['string', 'max:255'], 'accept_duplicate' => ['sometimes', 'boolean']];
        }

        return $r;
    }
}
