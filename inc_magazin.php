<?php
/**
 * Zeitschriftenindex (Retro Gamer, RETURN): Hilfsfunktionen für Normalisierung, Heftbezeichnungen, Abgleich mit der Sammlung
 * und Abfragen für view.php. Nur für Admins (die Seiten prüfen is_admin() selbst).
 *
 * Tabellen (Migration 2026-12-11_01): Magazin_Artikel, Sammlung_Artikel, Magazin_Heft. Die Artikeldaten kommen nicht aus dem Repo,
 * sondern aus einer lokal erzeugten Importdatei (tools/magazin_import.py).
 *
 * Reine Funktionen (ohne Datenbank, mit Unit-Tests): magazin_norm(), magazin_norm_vorspann(), magazin_ausgabe_label(),
 * magazin_heft_aus_bezeichnung(), magazin_status_regel(), magazin_magazine().
 */

/** Schlüssel => Anzeigename der Magazine. */
const MAGAZINE = ['retrogamer' => 'Retro Gamer', 'return' => 'RETURN'];
const MAGAZIN_TYPEN = ['spiel' => 'Spiel', 'hardware' => 'Hardware', 'sonstiges' => 'Sonstiges', 'offen' => 'offen'];
const MAGAZIN_STATUS = ['automatisch' => 'automatisch', 'vorschlag' => 'Vorschlag', 'bestaetigt' => 'bestätigt', 'abgelehnt' => 'abgelehnt'];

/**
 * Titel für den Vergleich vereinfachen: Klammerzusätze weg, Kleinschreibung, Umlaute/Akzente aufgelöst, führender und
 * nachgestellter Artikel („The …“, „…, The“) weg, Satzzeichen weg, römische Ziffern ab dem zweiten Wort als arabische.
 * Beide Seiten (Artikel und Sammlung) laufen durch dieselbe Funktion.
 */
function magazin_norm(string $titel): string {
    $s = (string)preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $titel);
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, [
        'ß' => 'ss', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'á' => 'a', 'à' => 'a', 'â' => 'a',
        'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ç' => 'c', '&' => ' and ',
        "'" => '', '’' => '', '`' => '', '´' => '',
    ]);
    $s = (string)preg_replace('/,\s*(the|der|die|das|a|an)\s*$/u', '', trim($s));
    $s = (string)preg_replace('/^(the|der|die|das|a|an)\s+/u', '', $s);
    $s = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    $roemisch = ['ii' => '2', 'iii' => '3', 'iv' => '4', 'v' => '5', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9', 'x' => '10'];
    $teile = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($teile as $i => $t) {
        if ($i > 0 && isset($roemisch[$t])) { $teile[$i] = $roemisch[$t]; }
    }
    return mb_substr(implode(' ', $teile), 0, 255, 'UTF-8');
}

/** Teil des Titels vor „:“, „ – “ oder „ - “ (Untertitel weg), normalisiert; leer, wenn es keinen Untertitel gibt oder der Rest zu kurz ist. */
function magazin_norm_vorspann(string $titel): string {
    if (!preg_match('/^(.{4,}?)(?::|\s[–—-]\s)/u', $titel, $m)) { return ''; }
    $n = magazin_norm($m[1]);
    return mb_strlen($n, 'UTF-8') >= 5 ? $n : '';
}

/** Ausgabe lesbar machen: `2015-3` → „3/2015“, `2015-SH1` → „Sonderheft 1/2015“, RETURN `60` → „Nr. 60“, `SH 4` → „Sonderheft 4“. Unbekanntes bleibt. */
function magazin_ausgabe_label(string $magazin, string $ausgabe): string {
    $a = trim($ausgabe);
    if ($magazin === 'return') {
        if (preg_match('/^\d+$/', $a)) { return 'Nr. ' . $a; }
        if (preg_match('/^SH\s*(\d+)$/i', $a, $m)) { return 'Sonderheft ' . $m[1]; }
        return $a;
    }
    if (preg_match('/^(\d{4})-(\d)$/', $a, $m)) { return $m[2] . '/' . $m[1]; }
    if (preg_match('/^(\d{4})-SH(\d*)$/i', $a, $m)) { return 'Sonderheft ' . ($m[2] !== '' ? $m[2] . '/' : '') . $m[1]; }
    if (preg_match('/^(\d{4})-\d\s+Jahrbuch$/i', $a, $m)) { return 'Jahrbuch ' . $m[1]; }
    return $a;
}

/**
 * Welches Magazin und welche Ausgabe steht in einer Sammlungsbezeichnung? `Return 60` → ['return','60'],
 * `Return Sonderausgabe 4 - Sega Mega Drive` → ['return','SH 4'], `Retro Gamer 3/2015` → ['retrogamer','2015-3'], `Retro Gamer Spezial 01_2016` → ['retrogamer','2016-SH1']; sonst null.
 * „Retro Gamer UK 166“ ist die britische Ausgabe und passt nicht zum deutschen Index.
 */
function magazin_heft_aus_bezeichnung(string $bezeichnung): ?array {
    $b = trim($bezeichnung);
    if (preg_match('/^return\s+(\d{1,3})$/i', $b, $m)) { return ['return', (string)(int)$m[1]]; }
    if (preg_match('/^return\s+sonder(?:ausgabe|heft)\s+(\d{1,2})(?!\d)/i', $b, $m)) { return ['return', 'SH ' . (int)$m[1]]; }
    if (preg_match('/^retro[ -]gamer\s+(\d{1,2})\s*[\/_-]\s*(\d{4})$/i', $b, $m)) { return ['retrogamer', (int)$m[2] . '-' . (int)$m[1]]; }
    if (preg_match('/^retro[ -]gamer\s+(?:sonderheft|spezial)\s+(\d{1,2})\s*[\/_-]\s*(\d{4})$/i', $b, $m)) { return ['retrogamer', (int)$m[2] . '-SH' . (int)$m[1]]; }
    return null;
}

/**
 * Status einer neuen Verknüpfung bei exaktem Titeltreffer: „automatisch“ nur, wenn Typ des Artikels und Art des Sammlungseintrags
 * zusammenpassen (Spielartikel ↔ Kategorie der Ebene „spiele“, Hardwareartikel ↔ andere Ebene) und der Artikel kein Serien-/Sammelartikel ist.
 * Alles andere wird nur vorgeschlagen.
 */
function magazin_status_regel(string $typ, ?string $ebene, bool $nurPruefung): string {
    if ($nurPruefung || $ebene === null || $ebene === '') { return 'vorschlag'; }
    if ($typ === 'spiel' && $ebene === 'spiele') { return 'automatisch'; }
    if ($typ === 'hardware' && $ebene !== 'spiele') { return 'automatisch'; }
    return 'vorschlag';
}

/**
 * Abgleich ausführen: Titel normalisieren, Artikel mit der Sammlung vergleichen, Hefte zuordnen.
 * Legt nur neue Verknüpfungen an (INSERT IGNORE): vorhandene Zeilen, auch bestätigte und abgelehnte, bleiben unverändert.
 * Rückgabe: Zähler ['norm', 'automatisch', 'vorschlag', 'hefte_neu', 'hefte_zugeordnet'].
 */
function magazin_abgleich(mysqli $conn): array {
    @set_time_limit(120);
    $z = ['norm' => 0, 'automatisch' => 0, 'vorschlag' => 0, 'hefte_neu' => 0, 'hefte_zugeordnet' => 0];

    // 1. Vergleichstitel der Artikel nachtragen
    $upd = $conn->prepare('UPDATE `Magazin_Artikel` SET `TitelNorm` = ? WHERE `ID` = ?');
    $res = $conn->query("SELECT `ID`, `Titel` FROM `Magazin_Artikel` WHERE `TitelNorm` = ''");
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
        $n = magazin_norm((string)$r['Titel']);
        if ($n === '') { continue; }
        $id = (int)$r['ID'];
        $upd->bind_param('si', $n, $id);
        $upd->execute();
        $z['norm']++;
    }

    // 2. Sammlung einlesen (Vergleichstitel, Ebene der Kategorie, Hefte)
    $exakt = [];     // norm => [[id, ebene], …]
    $anfang = [];    // erstes Wort => [[norm, id], …] (für Teiltreffer)
    $hefte = [];     // [magazin, ausgabe, id] (niedrigste ID zuerst)
    $res = $conn->query('SELECT S.`ID`, S.`Bezeichnung`, K.`Ebene` FROM `Sammlung` S LEFT JOIN `Kategorie` K ON K.`ID` = S.`Kategorie` ORDER BY S.`ID`');
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
        $bez = (string)($r['Bezeichnung'] ?? '');
        $id = (int)$r['ID'];
        $h = magazin_heft_aus_bezeichnung($bez);
        if ($h !== null) { $hefte[] = [$h[0], $h[1], $id]; }
        $n = magazin_norm($bez);
        if ($n === '') { continue; }
        $exakt[$n][] = [$id, $r['Ebene'] !== null ? (string)$r['Ebene'] : null];
        $anfang[explode(' ', $n, 2)[0]][] = [$n, $id];
    }

    // 3. Artikel vergleichen
    $ins = $conn->prepare("INSERT IGNORE INTO `Sammlung_Artikel` (`SammlungID`, `ArtikelID`, `Status`, `Trefferwert`) VALUES (?, ?, ?, ?)");
    $neu = function (int $sid, int $aid, string $status, int $wert) use ($ins, &$z): void {
        $ins->bind_param('iisi', $sid, $aid, $status, $wert);
        $ins->execute();
        if ($ins->affected_rows > 0) { $z[$status === 'automatisch' ? 'automatisch' : 'vorschlag']++; }
    };
    $res = $conn->query("SELECT `ID`, `Titel`, `TitelNorm`, `Typ`, `NurPruefung` FROM `Magazin_Artikel` WHERE `Typ` IN ('spiel','hardware','offen') AND `TitelNorm` <> ''");
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $a) {
        $aid = (int)$a['ID'];
        $norm = (string)$a['TitelNorm'];
        $nurP = ((int)$a['NurPruefung'] === 1);
        if (isset($exakt[$norm])) {
            foreach ($exakt[$norm] as [$sid, $ebene]) { $neu($sid, $aid, magazin_status_regel((string)$a['Typ'], $ebene, $nurP), 100); }
            continue;
        }
        $vor = magazin_norm_vorspann((string)$a['Titel']);
        if ($vor !== '' && isset($exakt[$vor])) {
            foreach ($exakt[$vor] as [$sid]) { $neu($sid, $aid, 'vorschlag', 80); }
            continue;
        }
        $kurz = [];
        foreach ($anfang[explode(' ', $norm, 2)[0]] ?? [] as [$sn, $sid]) {
            $kuerzer = strlen($sn) <= strlen($norm) ? $sn : $norm;
            if ((strlen($kuerzer) >= 8 || str_contains($kuerzer, ' ')) && (str_starts_with($sn, $norm . ' ') || str_starts_with($norm, $sn . ' '))) { $kurz[$sid] = true; }
        }
        if ($kurz && count($kurz) <= 5) {
            foreach (array_keys($kurz) as $sid) { $neu($sid, $aid, 'vorschlag', 60); }
        }
    }

    // 4. Hefte: je Magazin und Ausgabe ein Eintrag, Zuordnung zur Sammlung über die Bezeichnung
    $conn->query('INSERT IGNORE INTO `Magazin_Heft` (`Magazin`, `Ausgabe`) SELECT DISTINCT `Magazin`, `Ausgabe` FROM `Magazin_Artikel`');
    $z['hefte_neu'] = max(0, (int)$conn->affected_rows);
    $hu = $conn->prepare('UPDATE `Magazin_Heft` SET `SammlungID` = ? WHERE `Magazin` = ? AND `Ausgabe` = ? AND `SammlungID` IS NULL');
    foreach ($hefte as [$mag, $ausg, $sid]) {
        $hu->bind_param('iss', $sid, $mag, $ausg);
        $hu->execute();
        if ($hu->affected_rows > 0) { $z['hefte_zugeordnet']++; }
    }
    return $z;
}

/** Artikel eines Sammlungseintrags (nur automatische und bestätigte), neueste Ausgabe zuerst. `HeftSammlungID` = das Heft in der Sammlung (oder null). */
function magazin_artikel_fuer_objekt(mysqli $conn, int $sammlungId): array {
    $stmt = $conn->prepare(
        "SELECT a.`ID`, a.`Magazin`, a.`Titel`, a.`Rubrik`, a.`Ausgabe`, a.`Startseite`, a.`Bestelllink`, h.`SammlungID` AS HeftSammlungID
           FROM `Sammlung_Artikel` sa
           JOIN `Magazin_Artikel` a ON a.`ID` = sa.`ArtikelID`
           LEFT JOIN `Magazin_Heft` h ON h.`Magazin` = a.`Magazin` AND h.`Ausgabe` = a.`Ausgabe`
          WHERE sa.`SammlungID` = ? AND sa.`Status` IN ('automatisch','bestaetigt')
          ORDER BY a.`Magazin`, a.`AusgabeSort` DESC, a.`ID`");
    $stmt->bind_param('i', $sammlungId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/** Ist dieser Sammlungseintrag ein Heft mit bekanntem Index? Dann die Artikel daraus: [['Magazin','Ausgabe','artikel'=>[…]], …]. */
function magazin_heft_inhalt(mysqli $conn, int $sammlungId): array {
    $stmt = $conn->prepare('SELECT `Magazin`, `Ausgabe` FROM `Magazin_Heft` WHERE `SammlungID` = ? ORDER BY `Magazin`, `Ausgabe`');
    $stmt->bind_param('i', $sammlungId);
    $stmt->execute();
    $hefte = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);   // vollständig lesen, bevor die nächste Abfrage vorbereitet wird
    $out = [];
    $art = $conn->prepare('SELECT `Titel`, `Rubrik`, `Startseite`, `Seiten`, `Autor` FROM `Magazin_Artikel` WHERE `Magazin` = ? AND `Ausgabe` = ? ORDER BY CAST(`Startseite` AS UNSIGNED), `ID` LIMIT 200');
    foreach ($hefte as $h) {
        $art->bind_param('ss', $h['Magazin'], $h['Ausgabe']);
        $art->execute();
        $out[] = ['Magazin' => (string)$h['Magazin'], 'Ausgabe' => (string)$h['Ausgabe'], 'artikel' => $art->get_result()->fetch_all(MYSQLI_ASSOC)];
    }
    return $out;
}

/** Bestelllink nur als https-Adresse ausgeben (sonst leer). */
function magazin_link_sicher(?string $url): string {
    $u = trim((string)$url);
    return preg_match('~^https://[^\s<>"\']+$~i', $u) ? $u : '';
}
