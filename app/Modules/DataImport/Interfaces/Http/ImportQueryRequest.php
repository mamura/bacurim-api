<?php

namespace App\Modules\DataImport\Interfaces\Http;

use Illuminate\Foundation\Http\FormRequest;

final class ImportQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1', 'max:1000000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }
}
