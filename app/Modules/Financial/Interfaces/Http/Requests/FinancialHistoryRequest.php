<?php

namespace App\Modules\Financial\Interfaces\Http\Requests;

final class FinancialHistoryRequest extends FinancialQueryRequest
{
    protected function filters(): array
    {
        return [];
    }

    protected function sorts(): array
    {
        return ['created_at'];
    }
}
