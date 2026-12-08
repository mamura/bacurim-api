<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

final class FinancialTransferListRequest extends FinancialQueryRequest
{
    protected function filters(): array
    {
        return ['source_account_public_id' => ['sometimes', 'uuid'], 'destination_account_public_id' => ['sometimes', 'uuid'], 'effective_from' => ['sometimes', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d'], 'effective_to' => ['sometimes', 'regex:/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}$/D', 'date_format:Y-m-d', ...($this->filled('filter.effective_from') ? ['after_or_equal:filter.effective_from'] : [])]];
    }

    protected function sorts(): array
    {
        return ['effective_date', 'amount', 'created_at'];
    }
}
