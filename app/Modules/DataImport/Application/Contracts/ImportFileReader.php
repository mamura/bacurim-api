<?php

namespace App\Modules\DataImport\Application\Contracts;

interface ImportFileReader
{
    /** @return array{columns:list<string>,rows:list<array<string,string>>,row_numbers:list<int>} */
    public function read(string $filename, string $bytes): array;
}
