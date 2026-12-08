<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

final class RealizationListRequest extends FinancialQueryRequest
{
    protected function filters(): array
    {
        return ['commitment_public_id' => ['sometimes', 'uuid'], 'effective_from' => ['sometimes', 'date_format:Y-m-d'], 'effective_to' => ['sometimes', 'date_format:Y-m-d', ...($this->filled('filter.effective_from') ? ['after_or_equal:filter.effective_from'] : [])]];
    }

    protected function sorts(): array
    {
        return ['effective_date', 'amount', 'created_at'];
    }
}
