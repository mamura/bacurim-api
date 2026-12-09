<?php

namespace Tests\Unit;

use App\Modules\DataImport\Domain\InvalidImport;
use App\Modules\DataImport\Infrastructure\Files\DelimitedSpreadsheetReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImportFiles;

#[Group('security')]
class SpreadsheetMacroSafetyTest extends TestCase
{
    use ImportFiles;

    public function test_renamed_macro_workbook_is_rejected_without_executing_or_extracting_it(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bacurim-macro-');
        try {
            file_put_contents($path, $this->spreadsheet());
            $zip = new \ZipArchive;
            $zip->open($path);
            $zip->addFromString('xl/vbaProject.bin', 'untrusted');
            $zip->close();
            $this->expectException(InvalidImport::class);
            (new DelimitedSpreadsheetReader)->read('renamed.xlsx', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
