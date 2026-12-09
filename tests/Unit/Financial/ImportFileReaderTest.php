<?php

namespace Tests\Unit\Financial;

use App\Modules\DataImport\Domain\ImportNormalizer;
use App\Modules\DataImport\Domain\InvalidImport;
use App\Modules\DataImport\Infrastructure\Files\DelimitedSpreadsheetReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImportFiles;

#[Group('security')]
class ImportFileReaderTest extends TestCase
{
    use ImportFiles;

    public function test_xlsx_shared_strings_keep_large_decimal_text_and_real_row_number(): void
    {
        $r = (new DelimitedSpreadsheetReader)->read('ledger.xlsx', $this->spreadsheet());
        $this->assertSame(['Description', 'Amount'], $r['columns']);
        $this->assertSame('9999999999999999.99', $r['rows'][0]['Amount']);
        $this->assertSame([4], $r['row_numbers']);
    }

    public function test_csv_multiline_and_blank_rows_keep_original_line_reference(): void
    {
        $r = (new DelimitedSpreadsheetReader)->read('ledger.csv', "Description,Amount\n\"Two\nlines\",0.10\n\nNext,0.20");
        $this->assertSame([2, 5], $r['row_numbers']);
        $this->assertSame('0.10', $r['rows'][0]['Amount']);
    }

    public function test_zip_expansion_is_bounded(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zip-limit-');
        $z = new \ZipArchive;
        $z->open($path, \ZipArchive::OVERWRITE);
        $z->addFromString('bomb.xml', str_repeat('a', 10485761));
        $z->close();
        $bytes = file_get_contents($path);
        unlink($path);
        $this->expectException(InvalidImport::class);
        (new DelimitedSpreadsheetReader)->read('large.xlsx', $bytes);
    }

    public function test_invalid_dates_are_not_silently_rolled_forward(): void
    {
        $this->expectException(InvalidImport::class);
        (new ImportNormalizer)->candidate(['Date' => '31/02/2026'], ['columns' => ['competence_date' => 'Date'], 'date_format' => 'd/m/Y']);
    }
}
