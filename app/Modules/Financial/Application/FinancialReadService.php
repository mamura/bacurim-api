<?php

namespace App\Modules\Financial\Application;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialCategoryRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialFactStore;
use App\Modules\Financial\Application\Contracts\PublicApi\FinancialReadModel;
use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialSchedule;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class FinancialReadService implements FinancialReadModel
{
    public function __construct(private FinancialOperation $operation, private FinancialFactStore $store, private FinancialCalendar $calendar, private FinancialAccountRepository $accounts, private FinancialCategoryRepository $categories) {}

    public function read(TenantContext $context, callable $operation): mixed
    {
        return $this->operation->run($context, false, $operation);
    }

    public function referenceDate(TenantContext $context): string
    {
        return $this->read($context, fn () => $this->calendar->today($context)->value);
    }

    public function snapshot(TenantContext $context, string $from, string $through, array $filters = [], bool $forecast = false, ?string $referenceDate = null): array
    {
        return $this->read($context, function () use ($context, $from, $through, $filters, $forecast, $referenceDate) {
            new FinancialDate($from);
            new FinancialDate($through);
            if ($from > $through || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($through))->days > 3660) {
                throw new InvalidFinancialData('Use an ordered period of at most ten years.');
            }
            if (isset($filters['account_public_id'])) {
                $this->accounts->find($context, $filters['account_public_id']) ?? $this->operation->missing();
            }if (isset($filters['category_public_id'])) {
                $this->categories->find($context, $filters['category_public_id']) ?? $this->operation->missing();
            }
            $reference = $referenceDate ?? $this->calendar->today($context)->value;
            new FinancialDate($reference);
            $data = $this->store->snapshot($context, $from, $through, $reference, $filters, $forecast);
            if ($forecast) {
                $linked = [];
                foreach ($data['recurrence_occurrences'] as $o) {
                    $linked[$o['recurrence_public_id'].':'.$o['occurrence_date']] = true;
                }$virtual = [];
                foreach ($data['recurrence_rules'] as $r) {
                    $t = $r['template'];
                    $offset = (int) $t['due_days'];
                    $begin = (new \DateTimeImmutable(substr($from, 0, 7).'-01'))->modify("-{$offset} days")->format('Y-m-d');
                    $end = (new \DateTimeImmutable($through))->modify("-{$offset} days")->format('Y-m-d');
                    foreach (FinancialSchedule::occurrences(new FinancialDate($r['starts_on']), $r['frequency'], (int) $r['interval'], new FinancialDate($begin), new FinancialDate($end)) as $date) {
                        if (isset($linked[$r['public_id'].':'.$date])) {
                            continue;
                        }$virtual[] = ['public_id' => null, 'event_public_id' => null, 'recurrence_public_id' => $r['public_id'], 'occurrence_date' => $date, 'description' => $t['description'], 'nature' => $t['nature'] === 'income' ? 'receivable' : 'payable', 'pending_amount' => (new Money($t['amount']))->amount, 'due_date' => (new \DateTimeImmutable($date))->modify("+{$offset} days")->format('Y-m-d'), 'category_public_id' => $t['category_public_id'], 'source_kind' => 'recurrence_preview'];
                        if (count($virtual) > 20000) {
                            throw new InvalidFinancialData('Too many recurrence sources for one projection.');
                        }
                    }
                }$data['virtual_commitments'] = $virtual;
            }

            return $data;
        });
    }
}
