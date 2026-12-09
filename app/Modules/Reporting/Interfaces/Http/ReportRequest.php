<?php

namespace App\Modules\Reporting\Interfaces\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $date = ['regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'];
        $cash = in_array($this->route()->getActionMethod(), ['cashFlow', 'cashSources'], true);

        return ['from' => ['required', ...$date], 'through' => ['required', ...$date, 'after_or_equal:from'], 'category_public_id' => $cash ? ['prohibited'] : ['sometimes', 'uuid'], 'nature' => $cash ? ['prohibited'] : ['sometimes', 'in:income,cost,expense'], 'account_public_id' => $cash ? ['sometimes', 'uuid'] : ['prohibited'], 'compare_from' => $cash ? ['prohibited'] : ['required_with:compare_through', ...$date], 'compare_through' => $cash ? ['prohibited'] : ['required_with:compare_from', ...$date, 'after_or_equal:compare_from'], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    /** @return list<\Closure> */
    public function after(): array
    {
        return [function (Validator $v): void {
            foreach (array_keys($this->query()) as $key) {
                if (! in_array($key, array_keys($this->rules()), true)) {
                    $v->errors()->add((string) $key, 'Unsupported report query parameter.');
                }
            }
        }];
    }
}
