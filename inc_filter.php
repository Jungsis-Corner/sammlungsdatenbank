<?php
/**
 * Gemeinsamer Filter für die Sammlungsliste (index, view, edit, export, delete).
 * Baut den WHERE-Teil mit Platzhaltern (?) und liefert die Werte zum Binden,
 * damit keine Benutzereingaben im SQL-String landen.
 */

/** Maskiert LIKE-Platzhalter (% _ \) im Suchtext, damit er wörtlich gesucht wird. */
function like_escape(string $s): string {
    return addcslashes($s, "\\%_");
}

/**
 * @param array $f     Filterwerte: filter ('spiel', 'spiel_original', 'spiel_homebrew' oder Kategorie-ID exakt),
 *                     kat (Kategorie-ID; mit inkl=1 samt allen Unterkategorien über den Pfad), inkl, oh, material,
 *                     q, hersteller, publisher, verkaeufer, standort, box, verkauf (bool/'1'), einkaufsdatum (YYYY-MM-DD)
 * @param array $alias Tabellen-Aliase im jeweiligen Query: s = Sammlung, k = Kategorie, m = Material
 * @return array ['sql' => 'WHERE …' oder '', 'types' => 'ssi…', 'values' => [...]]
 */
function sammlung_filter_where(array $f, array $alias = ['s' => 'Sammlung', 'k' => 'Kategorie', 'm' => 'Material']): array {
    $s = $alias['s']; $k = $alias['k']; $m = $alias['m'];
    $w = []; $types = ''; $vals = [];

    $filter = (string)($f['filter'] ?? '');
    if     ($filter === 'spiel')          $w[] = "$k.Ebene = 'spiele'";
    elseif ($filter === 'spiel_original') $w[] = "$k.Ebene = 'spiele' AND $s.`Original/Homebrew`='Original'";
    elseif ($filter === 'spiel_homebrew') $w[] = "$k.Ebene = 'spiele' AND $s.`Original/Homebrew`='Homebrew'";
    elseif (is_numeric($filter))          { $w[] = "$s.Kategorie = ?"; $types .= 'i'; $vals[] = intval($filter); }

    // Kategorie-Knoten: exakt oder (inkl=1) mit allen Unterkategorien (Pfad beginnt mit dem Pfad des Knotens)
    $kat = intval($f['kat'] ?? 0);
    if ($kat > 0) {
        if (!empty($f['inkl'])) {
            $w[] = "$k.Pfad LIKE CONCAT((SELECT kp.Pfad FROM Kategorie kp WHERE kp.ID = ?), '%')";
        } else {
            $w[] = "$s.Kategorie = ?";
        }
        $types .= 'i'; $vals[] = $kat;
    }

    $oh = (string)($f['oh'] ?? '');
    if     ($oh === 'Original') $w[] = "$s.`Original/Homebrew`='Original'";
    elseif ($oh === 'Homebrew') $w[] = "$s.`Original/Homebrew`='Homebrew'";

    $material = (string)($f['material'] ?? '');
    if ($material !== '') { $w[] = "$m.Material LIKE ?"; $types .= 's'; $vals[] = like_escape($material) . '%'; }

    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $w[] = "($s.Bezeichnung LIKE ? OR $s.Barcode LIKE ? OR $s.Beschreibung LIKE ?)";
        $like = '%' . like_escape($q) . '%';
        $types .= 'sss'; array_push($vals, $like, $like, $like);
    }

    foreach (['hersteller' => 'Hersteller', 'publisher' => 'Publisher', 'verkaeufer' => '`Verkäufer`', 'standort' => 'Standort'] as $key => $col) {
        $id = intval($f[$key] ?? 0);
        if ($id) { $w[] = "$s.$col = ?"; $types .= 'i'; $vals[] = $id; }
    }

    $box = trim((string)($f['box'] ?? ''));
    if ($box !== '' && ctype_digit($box)) { $w[] = "$s.Box = ?"; $types .= 'i'; $vals[] = (int)$box; }

    $verkauf = $f['verkauf'] ?? false;
    if ($verkauf === true || $verkauf === '1' || $verkauf === 1) $w[] = "$s.`Zum Verkauf` = 1";

    $datum = trim((string)($f['einkaufsdatum'] ?? ''));
    if ($datum !== '' && preg_match('~^\d{4}-\d{2}-\d{2}$~', $datum)) {
        $w[] = "$s.Einkaufsdatum = ?"; $types .= 's'; $vals[] = $datum;
    }

    return [
        'sql'    => $w ? 'WHERE ' . implode(' AND ', $w) : '',
        'types'  => $types,
        'values' => $vals,
    ];
}

/** Parameter, die Liste, Detail, Bearbeiten, Löschen und Export an Rücksprung-Links weiterreichen (Filter, Sortierung, Seite). */
const FILTER_KEEP_KEYS = ['page', 'sort', 'dir', 'filter', 'kat', 'inkl', 'oh', 'material', 'q', 'hersteller', 'publisher', 'verkaeufer', 'standort', 'box', 'verkauf', 'einkaufsdatum'];

/**
 * Die weiterzureichenden Parameter aus $_POST oder $_GET (nur gesetzte, nicht leere Werte, in der Reihenfolge von FILTER_KEEP_KEYS).
 * @return array<string,mixed>
 */
function filter_keep_params(array $quelle): array {
    $out = [];
    foreach (FILTER_KEEP_KEYS as $k) {
        if (isset($quelle[$k]) && $quelle[$k] !== '') $out[$k] = $quelle[$k];
    }
    return $out;
}

/** Führt eine Abfrage als Prepared Statement aus und liefert das Ergebnis (mysqli_result). */
function db_select(mysqli $conn, string $sql, string $types = '', array $values = []): mysqli_result {
    $stmt = $conn->prepare($sql);
    if ($types !== '') { $stmt->bind_param($types, ...$values); }
    $stmt->execute();
    return $stmt->get_result();
}

/**
 * Sortierausdruck für die Box in natürlicher Reihenfolge (Box 2 vor Box 10, andere Namen wie "Regal" am Ende).
 * $alias = Alias der gejointen Tabelle Box (nur feste Namen aus dem Code, nie aus Benutzereingaben).
 */
function box_sort_sql(string $alias): string {
    return "CASE WHEN $alias.`Box` IS NULL THEN NULL WHEN $alias.`Box` REGEXP '^Box [0-9]+\$' THEN CAST(SUBSTRING($alias.`Box`, 5) AS UNSIGNED) ELSE 999999999 END";
}

/** Sortierungen der Sammlungsliste (Werte von ?sort=). */
const SAMMLUNG_SORTS = ['Bezeichnung', 'Kategorie', 'Jahr', '`Original/Homebrew`', 'Material', 'Zustand', 'Verpackung', 'Standort', 'Box',
    'Einkaufsdatum', 'Wert', 'Link zu YouTube', 'Getestet am', 'Getestet Status'];

/** Gültige Sortierung oder 'Bezeichnung'. */
function sammlung_sort(string $sort): string {
    if ($sort === 'Original/Homebrew') $sort = '`Original/Homebrew`';   // beide Schreibweisen kommen in Links vor
    return in_array($sort, SAMMLUNG_SORTS, true) ? $sort : 'Bezeichnung';
}

/**
 * ORDER BY der Sammlungsliste (ohne das Schlüsselwort), gemeinsam für Liste, Detail, Bearbeiten und Export,
 * damit „Nächster“ immer der nächste Eintrag der Liste ist. Unbekannte Sortierung = Bezeichnung, unbekannte Richtung = aufsteigend.
 * $alias wie bei sammlung_filter_where(), zusätzlich z = Zustand, vp = Verpackung, st = Standort, bx = Box (alle müssen gejoint sein).
 */
function sammlung_order_by(string $sort, string $dir, array $alias = ['s' => 'Sammlung', 'k' => 'Kategorie', 'm' => 'Material', 'z' => 'Zustand', 'vp' => 'Verpackung', 'st' => 'Standort', 'bx' => 'Box']): string {
    $s = $alias['s'];
    $sort = sammlung_sort($sort);
    $spalte = match ($sort) {
        'Kategorie'  => $alias['k'] . '.Kategorie',
        'Material'   => $alias['m'] . '.Material',
        'Zustand'    => $alias['z'] . '.Zustand',
        'Verpackung' => $alias['vp'] . '.Verpackung',
        'Standort'   => $alias['st'] . '.Standort',
        'Box'        => box_sort_sql($alias['bx']),
        default      => "$s.`" . trim($sort, '`') . '`',
    };
    $core = $spalte . (strtolower($dir) === 'desc' ? ' DESC' : ' ASC');
    if ($sort === 'Einkaufsdatum' || $sort === 'Getestet am') $core = "$spalte IS NULL, $core";   // ohne Datum ans Ende
    return "$core, $s.Bezeichnung ASC, $s.ID ASC";   // ID als letzter Schlüssel: gleiche Titel bleiben in fester Reihenfolge
}

/**
 * Kategorie-Baum als flache Liste in Anzeigereihenfolge (Kinder je Ebene alphabetisch).
 * @return array<int,array{id:int,name:string,depth:int,parent:?int,ebene:string,kinder:int}>
 */
function kategorie_baum(mysqli $conn): array {
    $nodes = []; $kids = [];
    $res = $conn->query("SELECT `ID`, `Kategorie`, `ParentID`, `Ebene` FROM `Kategorie`");
    while ($r = $res->fetch_assoc()) {
        $id = (int)$r['ID'];
        $nodes[$id] = ['id' => $id, 'name' => (string)$r['Kategorie'], 'parent' => $r['ParentID'] === null ? null : (int)$r['ParentID'], 'ebene' => (string)$r['Ebene']];
        $kids[$r['ParentID'] === null ? 0 : (int)$r['ParentID']][] = $id;
    }
    foreach ($kids as &$list) {
        usort($list, fn($a, $b) => strcasecmp($nodes[$a]['name'], $nodes[$b]['name']));
    }
    unset($list);
    $out = [];
    $walk = function (int $parent, int $depth) use (&$walk, &$out, $nodes, $kids) {
        foreach ($kids[$parent] ?? [] as $id) {
            $n = $nodes[$id]; $n['depth'] = $depth; $n['kinder'] = count($kids[$id] ?? []);
            $out[] = $n;
            $walk($id, $depth + 1);
        }
    };
    $walk(0, 0);
    return $out;
}

/**
 * Kaskade Marke/Plattform → Plattform → Typ für den Kategorie-Filter der Liste.
 * Liefert drei Stufen mit Auswahlwerten der Form "<ID>:<inkl>" (inkl = 1: samt Unterkategorien); "" = kein Kategorie-Filter.
 *   ['s1' => ['wahl' => '318:1', 'optionen' => [[wert, name], ...]],
 *    's2' => [... , 'leer' => '318:1' (Wert für "alle Plattformen")] | null,
 *    's3' => [...] | null,
 *    'pfad' => ['Atari', 'Atari VCS', 'Spiele']]   (Namen von der Wurzel bis zum gewählten Knoten, für die Filter-Chips)
 * Stufe 1 = Wurzelknoten (Marke oder Plattform ohne Marke), Stufe 2 = Plattformen einer Marke,
 * Stufe 3 = Typ: Alles (inkl. Unterkategorien) / Hardware & Zubehör (nur der Plattform-Knoten selbst) / die Kinder (Spiele, Anwendungen, Sonstiges).
 * Die Parameter bleiben kat und inkl; die Filterlogik steht weiter nur in sammlung_filter_where().
 */
function kategorie_kaskade(array $baum, int $kat, bool $inkl): array {
    $nodes = []; $kids = [];
    foreach ($baum as $n) {
        $nodes[$n['id']] = $n;
        $kids[$n['parent'] ?? 0][] = $n['id'];
    }
    $wert = fn(int $id, bool $mitKindern) => $id . ':' . (($mitKindern && !empty($kids[$id])) ? '1' : '0');
    $pfad = [];
    for ($id = $kat; $id && isset($nodes[$id]) && count($pfad) < 8; $id = $nodes[$id]['parent'] ?? 0) { array_unshift($pfad, $id); }
    $wurzel = $pfad[0] ?? 0;

    $opt1 = [];
    foreach ($kids[0] ?? [] as $id) { $opt1[] = [$wert($id, true), $nodes[$id]['name']]; }
    $out = [
        's1' => ['wahl' => $wurzel ? $wert($wurzel, true) : '', 'optionen' => $opt1],
        's2' => null, 's3' => null,
        'pfad' => array_map(fn($id) => $nodes[$id]['name'], $pfad),
    ];
    if (!$wurzel) return $out;

    // Plattform-Knoten: bei einer Marke die zweite Stufe, bei einer Wurzel-Plattform die Wurzel selbst
    $plattform = 0;
    if (($nodes[$wurzel]['ebene'] ?? '') === 'marke' && !empty($kids[$wurzel])) {
        $opt2 = [];
        foreach ($kids[$wurzel] as $id) { $opt2[] = [$wert($id, true), $nodes[$id]['name']]; }
        $p2 = $pfad[1] ?? 0;
        $out['s2'] = ['wahl' => $p2 ? $wert($p2, true) : '', 'leer' => $wert($wurzel, true), 'optionen' => $opt2];
        $plattform = $p2;
    } else {
        $plattform = $wurzel;
    }
    if ($plattform && !empty($kids[$plattform])) {
        $opt3 = [[$plattform . ':1', 'Alles (mit Unterkategorien)'], [$plattform . ':0', 'Hardware & Zubehör']];
        foreach ($kids[$plattform] as $id) { $opt3[] = [$wert($id, true), $nodes[$id]['name']]; }
        $typ = $pfad[count($pfad) - 1] ?? 0;
        $wahl3 = ($typ === $plattform) ? $plattform . ':' . ($inkl ? '1' : '0') : ($typ ? $wert($typ, true) : '');
        $out['s3'] = ['wahl' => $wahl3, 'optionen' => $opt3];
    }
    return $out;
}

/** Erlaubte Seitengrößen der Liste. */
const PAGE_SIZES = [25, 50, 100];

/**
 * Seitengröße der Liste: ?pp=… (nur 25, 50, 100), sonst der Cookie "pp", sonst 25.
 * index.php setzt den Cookie, damit Liste, Rückkehr aus Detail/Bearbeiten und delete.php dieselbe Größe benutzen.
 */
function page_size(): int {
    foreach ([$_GET['pp'] ?? null, $_COOKIE['pp'] ?? null] as $v) {
        if (is_string($v) && ctype_digit($v) && in_array((int)$v, PAGE_SIZES, true)) return (int)$v;
    }
    return 25;
}
