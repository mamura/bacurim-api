<?php

return [
    // Trusted deployment configuration; no timezone is accepted from a financial request.
    'default_timezone' => 'UTC',
    'organization_timezones' => [],
    'recurrence_runners' => json_decode((string) env('FINANCIAL_RECURRENCE_RUNNERS', '[]'), true, 512, JSON_THROW_ON_ERROR),
];
