<?php

namespace App\Modules\DataImport\Domain;

final class ImportNormalizer
{
    /** @param array<string,string> $raw
     * @param array<string,mixed> $mapping
     * @return array<string,mixed> */
    public function candidate(array $raw, array $mapping): array
    {
        $allowed = ['description', 'nature', 'amount', 'competence_date', 'due_date', 'category_public_id', 'account_public_id', 'effective_date', 'currency'];
        $out = [];
        foreach ($allowed as $field) {
            $column = $mapping['columns'][$field] ?? null;
            $value = $column === null ? ($mapping['defaults'][$field] ?? '') : ($raw[$column] ?? '');
            if (! is_string($value)) {
                throw new InvalidImport('Import fields must be text.');
            }$out[$field] = trim($value);
        }
        if (($mapping['amount_format'] ?? 'decimal_dot') === 'decimal_comma') {
            if (! preg_match('/^(?:0|[1-9][0-9]*|[1-9][0-9]{0,2}(?:\.[0-9]{3})+)(?:,[0-9]{1,2})?$/D', $out['amount'])) {
                throw new InvalidImport('Invalid decimal comma amount.');
            }
            $out['amount'] = str_replace(',', '.', str_replace('.', '', $out['amount']));
        }
        $format = $mapping['date_format'] ?? 'Y-m-d';
        foreach (['competence_date', 'due_date', 'effective_date'] as $field) {
            if ($out[$field] === '') {
                continue;
            }if ($format === 'excel') {
                if (! preg_match('/^[0-9]+(?:\.0+)?$/D', $out[$field]) || (int) $out[$field] < 61 || (int) $out[$field] > 2958465) {
                    throw new InvalidImport('Invalid Excel 1900 date.');
                }$out[$field] = (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int) $out[$field].' days')->format('Y-m-d');
            } else {
                $d = \DateTimeImmutable::createFromFormat('!'.$format, $out[$field]);
                if (! $d || $d->format($format) !== $out[$field]) {
                    throw new InvalidImport('Invalid mapped date.');
                }$out[$field] = $d->format('Y-m-d');
            }
        }
        foreach (['category_public_id', 'account_public_id'] as $field) {
            $map = $mapping[$field === 'category_public_id' ? 'category_map' : 'account_map'] ?? [];
            $out[$field] = $map[$out[$field]] ?? $out[$field];
        }
        if ($out['account_public_id'] === '' && $out['effective_date'] !== '') {
            throw new InvalidImport('An account is required when an effective date is mapped.');
        }
        $out['currency'] = $out['currency'] === '' ? 'BRL' : $out['currency'];
        if ($out['account_public_id'] === '') {
            unset($out['account_public_id'],$out['effective_date']);
        }

        return $out;
    }
}
