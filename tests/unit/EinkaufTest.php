<?php
use PHPUnit\Framework\TestCase;

/** Filter und Sortierung der Einkaufsliste aus inc_einkauf.php. */
final class EinkaufTest extends TestCase
{
    public function testOhneParameter(): void
    {
        $f = einkauf_filter([]);
        $this->assertSame(['', '', [], 'Lieferdatum', 'asc'], [$f['where'], $f['types'], $f['args'], $f['sort'], $f['dir']]);
        $this->assertStringEndsWith(' ASC, E.ID DESC', $f['order']);
    }

    public function testAlleFilter(): void
    {
        $f = einkauf_filter(['q' => ' a% ', 'status' => 'offen', 'kategorie' => '5', 'verkaeufer' => '7', 'kickstarter' => 'ja', 'db_status' => 'offen', 'jahr' => '2025', 'monat' => '12', 'sort' => 'Preis', 'dir' => 'desc']);
        $this->assertSame('siiss', $f['types']);
        $this->assertSame(['%a\\%%', 5, 7, '2025-12-01', '2026-01-01'], $f['args']);
        $this->assertSame(strlen($f['types']), substr_count($f['where'], '?'));
        $this->assertStringContainsString('E.Kickstarter = 1', $f['where']);
        $this->assertStringContainsString('E.DB_Eintrag_erstellt = 0', $f['where']);
        $this->assertSame('E.Preis DESC, E.ID DESC', $f['order']);
    }

    public function testGanzesJahr(): void
    {
        $this->assertSame(['2025-01-01', '2026-01-01'], einkauf_filter(['jahr' => '2025', 'monat' => '13'])['args']);
    }

    public function testUngueltigeWerte(): void
    {
        $f = einkauf_filter(['q' => ['x'], 'status' => ['x'], 'sort' => 'x; DROP', 'dir' => 'x', 'jahr' => '999999']);
        $this->assertSame(['', '', 'Lieferdatum', 'asc'], [$f['q'], $f['where'], $f['sort'], $f['dir']]);
    }
}
