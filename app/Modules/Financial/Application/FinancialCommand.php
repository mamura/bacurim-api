<?php

namespace App\Modules\Financial\Application;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class FinancialCommand
{
    public function __construct(private FinancialOperation $operation, private FinancialLifecycleWriter $writer) {}

    /**
     * @param  array<array-key,mixed>  $payload
     * @param  callable():array<string,mixed>  $action
     * @return array<string,mixed>
     */
    public function run(TenantContext $context, string $key, string $name, array $payload, callable $action): array
    {
        return $this->operation->run($context, true, function () use ($context, $key, $name, $payload, $action) {
            FinancialText::uuid($key);
            $fingerprint = hash('sha256', json_encode([$name, $payload], JSON_THROW_ON_ERROR));
            $cached = $this->writer->replay($context, $key, $fingerprint);
            if ($cached !== null) {
                return $cached;
            }
            $response = $action();
            $this->writer->remember($context, $key, $fingerprint, $response);

            return $response;
        });
    }
}
