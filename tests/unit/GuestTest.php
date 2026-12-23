<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Gastregeln aus inc_guest.php (Standardliste, da die Test-config.php leer ist). */
final class GuestTest extends TestCase
{
    public function testFilterAufAusgeblendeteFelderEntfallen(): void
    {
        $this->assertSame(
            ['q' => 'pong', 'kat' => '5', 'verkaeufer' => '3', 'einkaufsdatum' => '2020-01-01'],
            guest_clean_params(['q' => 'pong', 'standort' => '1', 'box' => '2', 'kat' => '5', 'verkaeufer' => '3', 'einkaufsdatum' => '2020-01-01'])
        );
    }

    public static function gesperrteSortierungen(): array
    {
        return [['Standort'], ['Box'], ['Wert'], ['Getestet am'], ['Getestet Status']];
    }

    #[DataProvider('gesperrteSortierungen')]
    public function testSortierungNachAusgeblendetenFeldernEntfaellt(string $sort): void
    {
        $this->assertSame(['page' => '2'], guest_clean_params(['page' => '2', 'sort' => $sort, 'dir' => 'desc']));
    }

    public function testUebrigeSortierungenBleiben(): void
    {
        foreach (['Bezeichnung', 'Jahr', 'Einkaufsdatum'] as $sort) {
            $p = ['sort' => $sort, 'dir' => 'desc'];
            $this->assertSame($p, guest_clean_params($p));
        }
        $this->assertSame(['sort' => ['x']], guest_clean_params(['sort' => ['x']]));
    }

    public function testIsBot(): void
    {
        foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'curl/8.5.0', 'facebookexternalhit/1.1', ''] as $ua) {
            $this->assertTrue(is_bot($ua), $ua);
        }
        foreach ([
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.0.0',
            'Mozilla/5.0 (Linux; Android 13; CUBOT NOTE 50) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36',
        ] as $ua) {
            $this->assertFalse(is_bot($ua), $ua);
        }
    }
}
