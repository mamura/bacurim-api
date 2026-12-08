<?php

namespace App\Modules\Financial\Application\Data;

final readonly class RealizationInput
{
    public function __construct(public string $accountPublicId, public string $amount, public string $effectiveDate, public int $version, public string $idempotencyKey) {}
}
