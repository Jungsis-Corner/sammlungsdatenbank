<?php
use PHPUnit\Framework\TestCase;

/** Zeitschriftenindex (inc_magazin.php): Normalisierung, Heftbezeichnungen, Statusregel, Links (ohne Datenbank). */
final class MagazinTest extends TestCase
{
    public static function normFaelle(): array
    {
        return [
            'Groß/klein, Satzzeichen'      => ['Super Hang-On', 'super hang on'],
            'Artikel vorn'                 => ['The 7th Guest', '7th guest'],
            'Artikel hinten (RETURN)'      => ['Abduction of Oscar Z, The', 'abduction of oscar z'],
            'Systemklammer weg'            => ['Phantom Leap (Amiga)', 'phantom leap'],
            'Römisch → arabisch'           => ['Final Fantasy VII', 'final fantasy 7'],
            'Erstes Wort bleibt römisch'   => ['X-Men', 'x men'],
            'Arabisch gleich'              => ['Final Fantasy 7', 'final fantasy 7'],
            'Umlaute'                      => ['Größe Überflieger', 'groesse ueberflieger'],
            'Und-Zeichen'                  => ['Dungeons & Dragons', 'dungeons and dragons'],
            'Apostroph entfällt'           => ["Ian Livingstone's Deathtrap", 'ian livingstones deathtrap'],
            'Zahl als Titel'               => ['1942', '1942'],
            'nur Klammer'                  => ['(Serie)', ''],
            'Leerzeichen und Doppelte'     => ["  Alone   in the  Dark ", 'alone in the dark'],
        ];
    }

    /** @dataProvider normFaelle */
    #[\PHPUnit\Framework\Attributes\DataProvider('normFaelle')]
    public function testNorm(string $in, string $soll): void
    {
        $this->assertSame($soll, magazin_norm($in));
    }

    public function testNormGleichBeiAbweichendenSchreibweisen(): void
    {
        $this->assertSame(magazin_norm('7th Guest'), magazin_norm('The 7th Guest'));
        $this->assertSame(magazin_norm('Alone in the Dark'), magazin_norm('Alone In The Dark'));
        $this->assertNotSame(magazin_norm('Gauntlet'), magazin_norm('Gauntlet II'));
    }

    public function testVorspann(): void
    {
        $this->assertSame('leisure suit larry', magazin_norm_vorspann('Leisure Suit Larry: Yacht nach Liebe ???'));
        $this->assertSame('elite', magazin_norm_vorspann('Elite – Der Klassiker'));
        $this->assertSame('', magazin_norm_vorspann('Elite'));
        $this->assertSame('', magazin_norm_vorspann('Zak: Kurz'), 'zu kurzer Vorspann');
    }

    public static function ausgabeFaelle(): array
    {
        return [
            ['retrogamer', '2015-3', '3/2015'],
            ['retrogamer', '2015-SH1', 'Sonderheft 1/2015'],
            ['retrogamer', '2025-SH', 'Sonderheft 2025'],
            ['retrogamer', '2016-1 Jahrbuch', 'Jahrbuch 2016'],
            ['retrogamer', 'unbekannt', 'unbekannt'],
            ['return', '60', 'Nr. 60'],
            ['return', 'SH 4', 'Sonderheft 4'],
            ['return', 'SH4', 'Sonderheft 4'],
            ['return', 'x', 'x'],
        ];
    }

    /** @dataProvider ausgabeFaelle */
    #[\PHPUnit\Framework\Attributes\DataProvider('ausgabeFaelle')]
    public function testAusgabeLabel(string $mag, string $in, string $soll): void
    {
        $this->assertSame($soll, magazin_ausgabe_label($mag, $in));
    }

    public function testHeftAusBezeichnung(): void
    {
        $this->assertSame(['return', '60'], magazin_heft_aus_bezeichnung('Return 60'));
        $this->assertSame(['return', '60'], magazin_heft_aus_bezeichnung('  RETURN 060 '));
        $this->assertSame(['return', 'SH 4'], magazin_heft_aus_bezeichnung('Return Sonderausgabe 4 - Sega Mega Drive'));
        $this->assertSame(['return', 'SH 1'], magazin_heft_aus_bezeichnung('Return Sonderausgabe 1'));
        $this->assertSame(['retrogamer', '2015-3'], magazin_heft_aus_bezeichnung('Retro Gamer 3/2015'));
        $this->assertSame(['retrogamer', '2012-1'], magazin_heft_aus_bezeichnung('retro Gamer 01/2012'));
        $this->assertSame(['retrogamer', '2016-SH1'], magazin_heft_aus_bezeichnung('retro Gamer Spezial 01_2016'));
        $this->assertSame(['retrogamer', '2021-SH1'], magazin_heft_aus_bezeichnung('retro Gamer Sonderheft 01_2021'));
        $this->assertNull(magazin_heft_aus_bezeichnung('Retro Gamer UK 166'));
        $this->assertNull(magazin_heft_aus_bezeichnung('Retro Gamer'));
        $this->assertNull(magazin_heft_aus_bezeichnung('Return To Castle Wolfenstein'));
        $this->assertNull(magazin_heft_aus_bezeichnung('Return Verlag'));
        $this->assertNull(magazin_heft_aus_bezeichnung('Return 1234'));
        $this->assertNull(magazin_heft_aus_bezeichnung(''));
    }

    public function testStatusRegel(): void
    {
        $this->assertSame('automatisch', magazin_status_regel('spiel', 'spiele', false));
        $this->assertSame('vorschlag', magazin_status_regel('spiel', 'plattform', false), 'Spielartikel, aber Gerät in der Sammlung');
        $this->assertSame('automatisch', magazin_status_regel('hardware', 'plattform', false));
        $this->assertSame('vorschlag', magazin_status_regel('hardware', 'spiele', false));
        $this->assertSame('vorschlag', magazin_status_regel('offen', 'spiele', false));
        $this->assertSame('vorschlag', magazin_status_regel('spiel', 'spiele', true), 'Serie/Sammelartikel nur über die Prüfliste');
        $this->assertSame('vorschlag', magazin_status_regel('spiel', null, false), 'Kategorie unbekannt');
    }

    public function testLinkSicher(): void
    {
        $this->assertSame('https://www.retro-gamer.de/shop/x/', magazin_link_sicher(' https://www.retro-gamer.de/shop/x/ '));
        $this->assertSame('', magazin_link_sicher('javascript:alert(1)'));
        $this->assertSame('', magazin_link_sicher('http://example.org/'));
        $this->assertSame('', magazin_link_sicher('https://a.de/"><script>'));
        $this->assertSame('', magazin_link_sicher(null));
    }

    public function testKonstanten(): void
    {
        $this->assertSame(['retrogamer', 'return'], array_keys(MAGAZINE));
        $this->assertSame(['spiel', 'hardware', 'sonstiges', 'offen'], array_keys(MAGAZIN_TYPEN));
    }
}
