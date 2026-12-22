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
}
