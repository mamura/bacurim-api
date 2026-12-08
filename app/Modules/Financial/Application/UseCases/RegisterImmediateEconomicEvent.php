<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Data\CreateEconomicEventInput;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\FinancialCommand;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class RegisterImmediateEconomicEvent
{
    public function __construct(private FinancialCommand $commands, private ManageEconomicEvents $events, private RegisterFinancialRealization $realizations) {}

    /** @return array<string,mixed> */
    public function execute(TenantContext $ctx, CreateEconomicEventInput $event, string $account, string $date, string $key): array
    {
        return $this->commands->run($ctx, $key, 'immediate', [$event->description, $event->nature->value, $event->amount, $event->currency, $event->competenceDate, $event->categoryPublicId, $event->dueDate, $event->expectedAmount, $account, $date], function () use ($ctx, $event, $account, $date, $key) {
            $record = $this->events->create($ctx, $event);
            $c = $record->commitments[0];
            $realization = $this->realizations->record($ctx, $c->identity->publicId, new RealizationInput($account, $c->expectedAmount->amount, $date, 1, $key), $c->nature);

            return ['event_public_id' => $record->event->identity->publicId, 'commitment_public_id' => $c->identity->publicId, 'realization' => $realization];
        });
    }
}
