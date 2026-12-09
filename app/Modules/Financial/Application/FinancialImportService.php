<?php

namespace App\Modules\Financial\Application;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCategoryRepository;
use App\Modules\Financial\Application\Contracts\Persistence\ImportSourceStore;
use App\Modules\Financial\Application\Contracts\PublicApi\FinancialImportGateway;
use App\Modules\Financial\Application\Data\CreateEconomicEventInput;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\ManageEconomicEvents;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\FinancialStatus;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class FinancialImportService implements FinancialImportGateway
{
    public function __construct(private FinancialOperation $operation, private FinancialCommand $commands, private FinancialCategoryRepository $categories, private FinancialAccountRepository $accounts, private ImportSourceStore $sources, private ManageEconomicEvents $events, private RegisterFinancialRealization $realizations) {}

    public function execute(TenantContext $context, bool $write, callable $operation): mixed
    {
        return $this->operation->run($context, $write, $operation);
    }

    public function preview(TenantContext $context, array $candidate): array
    {
        try {
            return $this->operation->run($context, false, function () use ($context, $candidate) {
                foreach (['description', 'nature', 'amount', 'competence_date', 'category_public_id', 'due_date'] as $f) {
                    if (! isset($candidate[$f]) || ! is_string($candidate[$f]) || $candidate[$f] === '') {
                        throw new ApplicationFailure(FailureKind::Validation, 'import.missing_field', 'Required financial fields are missing.');
                    }
                }
                $nature = EconomicNature::tryFrom($candidate['nature']);
                if ($nature === null) {
                    throw new ApplicationFailure(FailureKind::Validation, 'financial.invalid', 'Unsupported economic nature.');
                }
                $money = new Money($candidate['amount'], $candidate['currency'] ?? 'BRL');
                $money->requirePositive();
                $description = FinancialText::name($candidate['description']);
                $competence = new FinancialDate($candidate['competence_date']);
                $due = new FinancialDate($candidate['due_date']);
                $category = $this->categories->find($context, $candidate['category_public_id']) ?? $this->operation->missing();
                if ($category->status !== FinancialStatus::Active || $category->nature !== $nature) {
                    $this->operation->conflict('financial.category_inactive', 'Active compatible category required.');
                }
                $normalized = ['description' => $description, 'nature' => $nature->value, 'amount' => $money->amount, 'currency' => $money->currency, 'competence_date' => $competence->value, 'category_public_id' => $category->identity->publicId, 'due_date' => $due->value];
                if (! empty($candidate['account_public_id'])) {
                    $account = $this->accounts->find($context, (string) $candidate['account_public_id']) ?? $this->operation->missing();
                    if ($account->status !== FinancialStatus::Active) {
                        $this->operation->conflict('financial.account_inactive', 'Active account required.');
                    }if (empty($candidate['effective_date'])) {
                        throw new ApplicationFailure(FailureKind::Validation, 'import.missing_effective_date', 'Effective date is required for realized entries.');
                    }$normalized['account_public_id'] = $account->identity->publicId;
                    $normalized['effective_date'] = (new FinancialDate((string) $candidate['effective_date']))->value;
                }

                return ['candidate' => $normalized, 'errors' => [], 'possible_duplicate' => $this->sources->duplicate($context, $normalized)];
            });
        } catch (ApplicationFailure $e) {
            if (! in_array($e->kind, [FailureKind::Validation, FailureKind::NotFound, FailureKind::Conflict], true)) {
                throw $e;
            }

            return ['candidate' => $candidate, 'errors' => [$e->errorCode], 'possible_duplicate' => false];
        }
    }

    public function record(TenantContext $context, array $candidate, string $key, string $batch, string $row): array
    {
        return $this->commands->run($context, $key, 'import_row', [$candidate, $batch, $row], function () use ($context, $candidate, $batch, $row) {
            $preview = $this->preview($context, $candidate);
            if ($preview['errors'] !== []) {
                throw new ApplicationFailure(FailureKind::Validation, 'import.financial_validation', 'The financial row is no longer eligible.');
            }$t = $preview['candidate'];
            $e = $this->events->create($context, new CreateEconomicEventInput($t['description'], EconomicNature::from($t['nature']), $t['amount'], $t['competence_date'], $t['category_public_id'], $t['due_date'], origin: 'import'));
            $c = $e->commitments[0];
            $realization = null;
            if (isset($t['account_public_id'])) {
                $r = $this->realizations->record($context, $c->identity->publicId, new RealizationInput($t['account_public_id'], $t['amount'], $t['effective_date'], 1, $row), $c->nature);
                $realization = $r['public_id'];
            }
            $this->sources->link($context, $e->event->identity->publicId, $batch, $row);

            return ['event_public_id' => $e->event->identity->publicId, 'commitment_public_id' => $c->identity->publicId, 'realization_public_id' => $realization];
        });
    }
}
