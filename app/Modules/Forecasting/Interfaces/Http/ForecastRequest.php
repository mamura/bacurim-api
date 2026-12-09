<?php

namespace App\Modules\Forecasting\Interfaces\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ForecastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return $this->route()->getActionMethod() === 'sources' ? ['page' => ['sometimes', 'integer', 'min:1', 'max:1000000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']] : [];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $v): void {
            foreach (array_keys($this->query()) as $key) {
                if (! in_array($key, array_keys($this->rules()), true)) {
                    $v->errors()->add((string) $key, 'Unsupported projection query parameter.');
                }
            }
        }];
    }
}
