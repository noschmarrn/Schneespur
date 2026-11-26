<?php

namespace Tests\Feature;

use App\Support\CsvCell;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Eine Tabellenkalkulation führt Zellen, die mit = + - @ (oder Tab/CR davor)
 * beginnen, als Formel aus. Kundennamen, Notizen und der User-Agent im
 * Fahrer-Export kommen von außen. Zahlen — auch negative Temperaturen —
 * müssen aber Zahlen bleiben, deshalb nicht League\Csv\EscapeFormula.
 */
class CsvCellTest extends TestCase
{
    public static function cells(): array
    {
        return [
            'formel' => ['=HYPERLINK("http://x")', '\'=HYPERLINK("http://x")'],
            'at' => ['@SUM(A1)', "'@SUM(A1)"],
            'plus_befehl' => ['+cmd|x', "'+cmd|x"],
            'minus_text' => ['-A1+B1', "'-A1+B1"],
            'tab_formel' => ["\t=1", "'\t=1"],
            'cr_formel' => ["\r=1", "'\r=1"],
            'negative_dezimalzahl' => ['-3,5', '-3,5'],
            'negative_ganzzahl' => ['-12', '-12'],
            'tausender' => ['1.234,50', '1.234,50'],
            'telefon' => ['+49 851 123', '+49 851 123'],
            'name' => ['Müller', 'Müller'],
            'leer' => ['', ''],
        ];
    }

    #[DataProvider('cells')]
    public function test_escape(string $in, string $out): void
    {
        $this->assertSame($out, CsvCell::escape($in));
    }

    public function test_non_strings_pass_through(): void
    {
        $this->assertSame(42, CsvCell::escape(42));
        $this->assertSame(-3.5, CsvCell::escape(-3.5));
        $this->assertNull(CsvCell::escape(null));
    }

    public function test_escape_row_keeps_keys(): void
    {
        $this->assertSame(['a' => "'=1", 'b' => 'x'], CsvCell::escapeRow(['a' => '=1', 'b' => 'x']));
    }
}
