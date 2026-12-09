<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Contracts\Persistence\EconomicRecordRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCategoryRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCorrectionWriter;
use App\Modules\Financial\Application\Contracts\Persistence\FutureCommitmentStore;
use App\Modules\Financial\Application\Data\CreateEconomicEventInput;
use App\Modules\Financial\Application\Data\EconomicEventChanges;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialCommand;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\FinancialStatus;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialSchedule;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ManageFutureCommitments
{
    public function __construct(private FutureCommitmentStore $store, private EconomicRecordRepository $events, private ManageEconomicEvents $economic, private FinancialCorrectionWriter $corrections, private FinancialCategoryRepository $categories, private FinancialCommand $commands, private FinancialOperation $operation, private FinancialCalendar $calendar) {}

    /** @param list<array{amount:string,due_date:string}> $parts
     * @return array<string,mixed> */
    public function schedule(TenantContext $ctx, string $event, int $version, array $parts, string $key, ?int $count = null, ?string $first = null): array
    {
        return $this->commands->run($ctx, $key, 'installments', [$event, $version, $parts, $count, $first], function () use ($ctx, $event, $version, $parts, $count, $first) {
            $e = $this->events->find($ctx, $event) ?? $this->operation->missing();
            if ($count !== null) {
                $parts = FinancialSchedule::split($e->event->amount, $count, new FinancialDate($first ?? ''));
            }

            return $this->store->createSchedule($ctx, $event, $version, $parts);
        });
    }

    /**
     * @return array<string,mixed> */
    public function readSchedule(TenantContext $ctx, string $id): array
    {
        return $this->operation->run($ctx, false, fn () => $this->store->schedule($ctx, $id) ?? $this->operation->missing());
    }

    /** @param list<array<string,mixed>> $changes
     * @return array<string,mixed> */
    public function changeSchedule(TenantContext $ctx, string $id, array $changes, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'installment_changes', [$id, $changes, $reason], function () use ($ctx, $id, $changes, $reason) {
            $schedule = $this->store->schedule($ctx, $id) ?? $this->operation->missing();
            $eligible = [];
            foreach ($schedule['parts'] as $p) {
                $eligible[$p['commitment_public_id']] = $p;
            }foreach ($changes as $p) {
                $original = $eligible[$p['commitment_public_id']] ?? $this->operation->missing();
                if ($original['has_realizations']) {
                    $this->operation->conflict('financial.installment_history', 'Realized installments cannot be changed.');
                }$this->corrections->adjust($ctx, $p['commitment_public_id'], (int) $p['version'], new Money($p['valid_amount']), isset($p['due_date']) ? new FinancialDate($p['due_date']) : null, FinancialText::name($reason));
            }

            return $this->store->schedule($ctx, $id);
        });
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function createRecurrence(TenantContext $ctx, array $data, string $key): array
    {
        return $this->commands->run($ctx, $key, 'recurrence_create', $data, function () use ($ctx, $data) {
            $this->validateTemplate($ctx, $data['template']);
            new FinancialDate($data['starts_on']);
            FinancialSchedule::occurrences(new FinancialDate($data['starts_on']), $data['frequency'], (int) $data['interval'], new FinancialDate($data['starts_on']), new FinancialDate($data['starts_on']));
            $r = $this->store->createRule($ctx, $data);
            $this->generate($ctx, $r['public_id']);

            return $this->readRecurrence($ctx, $r['public_id']);
        });
    }

    /**
     * @return array<string,mixed> */
    public function readRecurrence(TenantContext $ctx, string $id): array
    {
        return $this->operation->run($ctx, false, function () use ($ctx, $id) {
            $r = $this->store->rule($ctx, $id) ?? $this->operation->missing();

            return [...$r, 'occurrences' => $this->store->occurrences($ctx, $id)];
        });
    }

    /**
     * @return FinancialPage<array<string,mixed>> */
    public function list(TenantContext $ctx, FinancialQuery $query): FinancialPage
    {
        return $this->operation->run($ctx, false, fn () => $this->store->rules($ctx, $query));
    }

    public function generate(TenantContext $ctx, string $id): int
    {
        return $this->operation->run($ctx, true, function () use ($ctx, $id) {
            $r = $this->store->rule($ctx, $id) ?? $this->operation->missing();
            if ($r['status'] !== 'active') {
                return 0;
            }$today = $this->calendar->today($ctx);
            $from = new FinancialDate(substr($today->value, 0, 7).'-01');
            $last = FinancialSchedule::monthly($from, 11);
            $through = new FinancialDate((new \DateTimeImmutable($last->value))->format('Y-m-t'));
            $existing = array_column($this->store->occurrences($ctx, $id), 'event_public_id', 'occurrence_date');
            $count = 0;
            foreach (FinancialSchedule::occurrences(new FinancialDate($r['starts_on']), $r['frequency'], $r['interval'], $from, $through) as $date) {
                if (isset($existing[$date])) {
                    continue;
                }$t = $r['template'];
                $due = (new \DateTimeImmutable($date))->modify('+'.(int) $t['due_days'].' days')->format('Y-m-d');
                $event = $this->economic->create($ctx, new CreateEconomicEventInput($t['description'], EconomicNature::from($t['nature']), $t['amount'], $date, $t['category_public_id'], $due, origin: 'recurrence'));
                $this->store->link($ctx, $id, $date, $event->event->identity->publicId);
                $count++;
            }

            return $count;
        });
    }

    /** @param array<string,mixed> $template
     * @return array<string,mixed> */
    public function changeRecurrence(TenantContext $ctx, string $id, int $version, string $from, array $template, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'recurrence_change', [$id, $version, $from, $template, $reason], function () use ($ctx, $id, $version, $from, $template, $reason) {
            new FinancialDate($from);
            FinancialText::name($reason);
            $r = $this->store->rule($ctx, $id) ?? $this->operation->missing();
            $this->validateTemplate($ctx, $template);
            if ($template['nature'] !== $r['template']['nature']) {
                $this->operation->conflict('financial.recurrence_nature', 'Economic nature cannot be reassigned.');
            }foreach ($this->store->occurrences($ctx, $id) as $occ) {
                if ($occ['occurrence_date'] < $from) {
                    continue;
                }$e = $this->events->find($ctx, $occ['event_public_id']) ?? $this->operation->missing();
                $due = (new \DateTimeImmutable($occ['occurrence_date']))->modify('+'.(int) $template['due_days'].' days')->format('Y-m-d');
                $this->economic->update($ctx, $e->event->identity->publicId, new EconomicEventChanges(description: $template['description'], amount: $template['amount'], categoryPublicId: $template['category_public_id'], dueDate: $due), $e->event->identity->version);
            }$this->store->changeRule($ctx, $id, $version, $template, 'active');

            return $this->readRecurrence($ctx, $id);
        });
    }

    /**
     * @return array<string,mixed> */
    public function terminate(TenantContext $ctx, string $id, int $version, string $key): array
    {
        return $this->commands->run($ctx, $key, 'recurrence_terminate', [$id, $version], function () use ($ctx, $id, $version) {
            $r = $this->store->rule($ctx, $id) ?? $this->operation->missing();

            return $this->store->changeRule($ctx, $id, $version, $r['template'], 'terminated');
        });
    }

    /** @param array<string,mixed> $t */
    private function validateTemplate(TenantContext $ctx, array $t): void
    {
        $category = $this->categories->find($ctx, $t['category_public_id']) ?? $this->operation->missing();
        FinancialText::name($t['description']);
        (new Money($t['amount']))->requirePositive();
        if ($category->nature->value !== $t['nature'] || $category->status !== FinancialStatus::Active) {
            $this->operation->conflict('financial.category_inactive', 'An active compatible category is required.');
        }if ((int) $t['due_days'] < 0 || (int) $t['due_days'] > 366) {
            throw new InvalidFinancialData('Due offset must be 0 to 366 days.');
        }
    }
}
