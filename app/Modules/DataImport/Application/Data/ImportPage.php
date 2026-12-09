<?php

namespace App\Modules\DataImport\Application\Data;

/** @template-covariant T */
final readonly class ImportPage
{
    /** @param list<T> $items */
    public function __construct(public array $items, public int $total) {}
}
