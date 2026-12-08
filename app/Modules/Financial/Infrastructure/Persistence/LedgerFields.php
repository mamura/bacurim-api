<?php

namespace App\Modules\Financial\Infrastructure\Persistence;

final class LedgerFields
{
    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function movement(array $row): array
    {
        $row['created_at'] = (new \DateTimeImmutable((string) $row['created_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');

        return array_intersect_key($row, array_flip(['public_id', 'account_public_id', 'direction', 'amount', 'currency', 'effective_date', 'origin', 'source_public_id', 'reverses_public_id', 'reason', 'created_by', 'created_at']));
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    public static function realization(array $row): array
    {
        $row['created_at'] = (new \DateTimeImmutable((string) $row['created_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');

        return array_intersect_key($row, array_flip(['public_id', 'commitment_public_id', 'movement_public_id', 'amount', 'currency', 'effective_date', 'created_by', 'created_at']));
    }
}
