<?php
/**
 * Einkaufsliste: Filter und Sortierung, gemeinsam für die Liste (einkauf.php) und das Blättern in einkauf_edit.php.
 * Erwartet die Aliase E = Einkauf, K = Kategorie, V = Verkäufer. Dazu die Prüfung der Formularwerte (einkauf_validate()).
 */
require_once __DIR__ . '/inc_filter.php';   // like_escape()
require_once __DIR__ . '/inc_format.php';   // parse_decimal(), datum_ungueltig()

/** SQL-Ausdruck, der eine Datumsspalte des Einkaufs robust als Datum liest ($spalte nur aus dem Code, nie aus der Anfrage). */
function einkauf_datum_sql(string $spalte): string {
    return "(CASE
      WHEN E.$spalte REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}' THEN DATE(E.$spalte)
      WHEN E.$spalte REGEXP '^[0-9]{2}\\.[0-9]{2}\\.[0-9]{4}$' THEN STR_TO_DATE(E.$spalte,'%d.%m.%Y')
      ELSE NULL
    END)";
}

/**
 * Liest Filter und Sortierung aus den Parametern der Liste ($_GET oder die Parameter der Rücksprung-Adresse).
 * Neuer Filter = nur hier (und im Formular von einkauf.php) ergänzen, dann stimmt auch das Blättern.
 * @return array{q:string,status:string,kategorie:int,verkaeufer:int,kickstarter:string,db_status:string,jahr:int,monat:int,
 *               sort:string,dir:string,where:string,types:string,args:array,order:string}
 */
function einkauf_filter(array $p): array {
    $text = fn(string $k, string $standard): string => isset($p[$k]) && is_scalar($p[$k]) ? (string)$p[$k] : $standard;
    $zahl = fn(string $k): int => (int)$text($k, '0');
    $f = [
        'q' => trim($text('q', '')), 'status' => $text('status', 'all'),
        'kategorie' => $zahl('kategorie'), 'verkaeufer' => $zahl('verkaeufer'),
        'kickstarter' => $text('kickstarter', 'all'),   // all | ja | nein
        'db_status' => $text('db_status', 'all'),       // all | offen | erfasst
        'jahr' => $zahl('jahr'), 'monat' => $zahl('monat'),
    ];

    $sortMap = [
        'ID'                      => 'E.ID',
        'Bestelldatum'            => 'E.Bestelldatum',
        'Lieferdatum'             => einkauf_datum_sql('Lieferdatum'),
        'Kickstarter_Lieferdatum' => einkauf_datum_sql('Kickstarter_Lieferdatum'),
        'Bezeichnung'             => 'E.Bezeichnung',
        'Kategorie'               => 'K.Kategorie',
        'Verkaeufer'              => 'V.`Verkäufer`',
        'Preis'                   => 'E.Preis',
        'Menge'                   => 'E.Menge',
        'Kickstarter'             => 'E.Kickstarter',
    ];
    $sort = $text('sort', 'Lieferdatum');
    if (!isset($sortMap[$sort])) $sort = 'Lieferdatum';
    $dir = strtolower($text('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

    $w = []; $types = ''; $args = [];
    if ($f['q'] !== '') { $w[] = 'E.Bezeichnung LIKE ?'; $types .= 's'; $args[] = '%' . like_escape($f['q']) . '%'; }

    // kein Vergleich mit '': das ist bei DATE-Spalten Fehler 1525
    if ($f['status'] === 'offen')         $w[] = "(E.Lieferdatum IS NULL OR E.Lieferdatum = '0000-00-00')";
    elseif ($f['status'] === 'geliefert') $w[] = "(E.Lieferdatum IS NOT NULL AND E.Lieferdatum <> '0000-00-00')";

    if ($f['kategorie'] > 0)  { $w[] = 'E.Kategorie = ?';  $types .= 'i'; $args[] = $f['kategorie']; }
    if ($f['verkaeufer'] > 0) { $w[] = 'E.Verkaeufer = ?'; $types .= 'i'; $args[] = $f['verkaeufer']; }

    if ($f['kickstarter'] === 'ja')       $w[] = 'E.Kickstarter = 1';
    elseif ($f['kickstarter'] === 'nein') $w[] = '(E.Kickstarter = 0 OR E.Kickstarter IS NULL)';

    if ($f['db_status'] === 'offen')       $w[] = '(E.DB_Eintrag_erstellt = 0 OR E.DB_Eintrag_erstellt IS NULL)';
    elseif ($f['db_status'] === 'erfasst') $w[] = 'E.DB_Eintrag_erstellt = 1';

    // Lieferung in einem Jahr oder Monat
    if ($f['jahr'] > 0 && $f['jahr'] <= 9998) {
        $ganzesJahr = $f['monat'] < 1 || $f['monat'] > 12;
        $start = sprintf('%04d-%02d-01', $f['jahr'], $ganzesJahr ? 1 : $f['monat']);
        $end   = (new DateTime($start))->modify($ganzesJahr ? '+1 year' : '+1 month')->format('Y-m-d');
        $d = einkauf_datum_sql('Lieferdatum');
        $w[] = "($d >= ? AND $d < ?)"; $types .= 'ss'; array_push($args, $start, $end);
    }

    return $f + [
        'sort' => $sort, 'dir' => $dir,
        'where' => $w ? 'WHERE ' . implode(' AND ', $w) : '', 'types' => $types, 'args' => $args,
        'order' => $sortMap[$sort] . ' ' . strtoupper($dir) . ', E.ID DESC',
    ];
}

/**
 * Prüft die Eingaben eines Einkaufs vor dem Speichern. $v = Formularwerte, $texte = sichtbarer Text der Suchfelder (Kategorie, Verkaeufer).
 * @return array<string,string> Feldname => Meldung (leer = alles in Ordnung)
 */
function einkauf_validate(array $v, array $texte): array {
    $f = [];
    if (preg_match('/^\s*$/u', $v['Bezeichnung'])) $f['Bezeichnung'] = 'Bitte eine Bezeichnung eingeben.';
    elseif (mb_strlen(trim($v['Bezeichnung'])) > 255) $f['Bezeichnung'] = 'Zu lang, möglich sind 255 Zeichen.';
    foreach (['Kategorie', 'Verkaeufer'] as $k) {
        $text = trim($texte[$k] ?? '');
        if ((int)$v[$k] <= 0 && $text !== '') $f[$k] = '„' . $text . '“ gibt es nicht. Bitte aus den Vorschlägen wählen oder zuerst unter Einstellungen anlegen.';
    }
    $preis = trim($v['Preis']);
    if ($preis !== '' && parse_decimal($preis) === null) $f['Preis'] = '„' . $preis . '“ ist kein gültiger Betrag. Bitte z. B. 12,50 eingeben.';
    $menge = trim($v['Menge']);
    if ($menge !== '' && (!ctype_digit($menge) || (int)$menge < 1 || (int)$menge > 100000)) $f['Menge'] = '„' . $menge . '“ ist keine gültige Menge.';
    foreach (['Bestelldatum', 'Lieferdatum', 'Kickstarter_Lieferdatum'] as $k) {
        if (datum_ungueltig($v[$k])) $f[$k] = '„' . trim($v[$k]) . '“ ist kein gültiges Datum.';
    }
    return $f;
}
