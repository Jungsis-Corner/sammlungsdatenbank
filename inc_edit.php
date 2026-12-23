<?php
/**
 * Bearbeiten-Formular (edit.php): Feldliste, Formularwerte einsammeln, Duplikat, Speichern.
 * Die Seite selbst (edit.php) lädt nur noch den Datensatz und gibt das Formular aus.
 * Reine Funktionen (edit_collect_values, edit_duplicate_values, edit_bind_types) sind in tests/unit/EditTest.php getestet.
 */

/**
 * Felder des Formulars in Anzeigereihenfolge (Spalte => Art). Keine Zeitstempel-Felder hier.
 * Das Formular benutzt Spaltennamen mit Leerzeichen als Unterstrich im HTML-Namen (Zum Verkauf = Zum_Verkauf).
 */
const EDIT_FIELDS = [
  'Bezeichnung'       => 'text',
  'Kategorie'         => 'select',
  'Jahr'              => 'text',
  'Hersteller'        => 'select',
  'Publisher'         => 'select',
  'Seriennummer'      => 'text',
  'Anzahl'            => 'number',
  'Original/Homebrew' => 'select',
  'Zustand'           => 'select',
  'Verpackung Status' => 'select',
  'Verpackung'        => 'select',
  'Datenträger Status' => 'select',
  'Datentraeger'      => 'select',
  'Anleitung Status'  => 'select',
  'Sonstiges'         => 'checkbox',
  'Sonstiges Beschreibung' => 'text',
  'Material'          => 'select',
  'Standort'          => 'select',
  'Zum Verkauf'       => 'checkbox',
  'VerbautIn'         => 'select',
  'Box'               => 'select',
  'ISBN'              => 'text',
  'Barcode'           => 'text',
  'Einkaufsdatum'     => 'date',
  'Verkäufer'         => 'select',
  'Einkaufspreis'     => 'text',
  'Wert'              => 'text',
  'Getestet am'       => 'date',
  'Getestet Status'   => 'select',
  'Link zum Blog'     => 'text',
  'Link zu YouTube'   => 'text',
  'Beschreibung'      => 'textarea',
  'SammlungBild1'     => 'text',
];

/** Selects, die numerische IDs speichern (Fremdschlüssel); leere Auswahl wird NULL. */
const EDIT_FK_COLS = [
    'Hersteller', 'Publisher', 'Kategorie', 'Zustand', 'Verpackung',
    'Datentraeger', 'Material', 'Standort', 'Verkäufer', 'VerbautIn', 'Box',
];

/** Felder mit Such-Textfeld: die ID wird notfalls aus dem sichtbaren Text nachgeschlagen. */
const EDIT_LOOKUP_SEARCH_COLS = ['Kategorie', 'Hersteller', 'Publisher', 'Verkäufer'];

/** Typen-String für bind_param in der Reihenfolge von EDIT_FIELDS (i = Ganzzahl/Fremdschlüssel, sonst s). */
function edit_bind_types(): string {
    $t = '';
    foreach (EDIT_FIELDS as $col => $kind) {
        $t .= ($kind === 'number' || in_array($col, EDIT_FK_COLS, true)) ? 'i' : 's';
    }
    return $t;
}

/**
 * Liest die Formularwerte (aus $_POST) in die Spalten der Tabelle Sammlung.
 * Leere Fremdschlüssel und Jahr ergeben NULL (nie 0), Geld per parse_decimal(), Datum als YYYY-MM-DD,
 * Bild als relativer Pfad. $lookupId($tabelle, $spalte, $idRoh, $textRoh) löst Suchfelder ohne ID auf.
 * @return array<string,mixed> Spalte => Wert, in der Reihenfolge von EDIT_FIELDS
 */
function edit_collect_values(array $post, callable $lookupId): array {
    $vals = [];
    foreach (EDIT_FIELDS as $col => $kind) {
        $name = str_replace(' ', '_', $col); // HTML-Name wie im Formular

        if ($kind === 'checkbox') {
            // Checkbox => 1 wenn gesetzt, sonst 0
            $vals[$col] = isset($post[$name]) ? 1 : 0;
            continue;
        }

        if ($kind === 'number') {
            $vals[$col] = (int)($post[$name] ?? 0);
            continue;
        }

        if ($kind === 'date') {
            $vals[$col] = parse_datum($post[$name] ?? '');   // leer oder ungültig = NULL (ungültige meldet edit_validate())
            continue;
        }

        if ($kind === 'select') {
            if ($col === 'Original/Homebrew') {
                // Dropdown mit „Original | Homebrew“, Default = Original
                $v = trim((string)($post[$name] ?? ''));
                $vals[$col] = ($v === 'Homebrew') ? 'Homebrew' : 'Original';
            } elseif (in_array($col, EDIT_FK_COLS, true)) {
                // klassische FK-Selects -> als int
                if (in_array($col, EDIT_LOOKUP_SEARCH_COLS, true)) {
                    // Such-Textfelder: ID notfalls aus dem sichtbaren Text nachschlagen
                    $vals[$col] = $lookupId($col, $col, $post[$name] ?? '', $post[$name . '_text'] ?? '');
                } else {
                    $vals[$col] = (int)($post[$name] ?? 0);
                }
                // Keine Auswahl = NULL (nicht 0): "keine Angabe" für spätere Fremdschlüssel
                if ((int)$vals[$col] <= 0) $vals[$col] = null;
            } else {
                // übrige selects als string
                $vals[$col] = (string)($post[$name] ?? '');
            }
            continue;
        }

        // Jahr (Zahlenspalte): leer, 0 oder keine ganze Zahl = NULL (nicht 0)
        if ($col === 'Jahr') {
            $t = trim((string)($post[$name] ?? ''));
            $vals[$col] = (ctype_digit($t) && (int)$t > 0 && (int)$t <= 9999) ? (int)$t : null;
            continue;
        }

        // Bild: eingefügte WordPress-URL als relativen Pfad speichern
        if ($col === 'SammlungBild1') {
            $vals[$col] = image_normalize_for_storage($post[$name] ?? '');
            continue;
        }

        // Geldbeträge (DECIMAL): Komma/Punkt, leer oder ungültig = NULL
        if ($col === 'Einkaufspreis' || $col === 'Wert') {
            $vals[$col] = parse_decimal($post[$name] ?? '');
            continue;
        }

        // text/textarea oder alles andere als String
        $vals[$col] = (string)($post[$name] ?? '');
    }
    return $vals;
}

/**
 * Werte für ein Duplikat: Titel mit „(Kopie)“ bzw. „(Kopie N)“, ohne Bild, Testdaten und „Zum Verkauf“.
 * $action 'dup' leert zusätzlich Einkaufsdatum, Einkaufspreis und Wert; 'dup_keepcost' behält sie.
 */
function edit_duplicate_values(array $vals, string $action): array {
    // Titel duplizieren und kennzeichnen
    $title = (string)($vals['Bezeichnung'] ?? '');
    if ($title !== '') {
        if (preg_match('/\s\(Kopie(?:\s(\d+))?\)$/u', $title, $m)) {
            $n = isset($m[1]) ? ((int)$m[1] + 1) : 2;
            $title = preg_replace('/\s\(Kopie(?:\s\d+)?\)$/u', ' (Kopie ' . $n . ')', $title);
        } else {
            $title .= ' (Kopie)';
        }
        $vals['Bezeichnung'] = $title;
    }
    // Bild leeren
    if (array_key_exists('SammlungBild1', $vals)) $vals['SammlungBild1'] = '';
    // Preis/Datum/Wert ggf. leeren
    if ($action === 'dup') {
        foreach (['Einkaufsdatum','Einkaufspreis','Wert'] as $c) {
            if (array_key_exists($c, $vals)) $vals[$c] = null;
        }
    }
    // Testdaten werden bei JEDEM Duplikat zurückgesetzt (auch bei "dup_keepcost"),
    // da ein neues Duplikat noch nicht getestet wurde.
    foreach (['Getestet am','Getestet Status'] as $c) {
        if (array_key_exists($c, $vals)) $vals[$c] = ($c === 'Getestet am') ? null : '';
    }
    // "Zum Verkauf" ebenfalls zurücksetzen - das Duplikat ist noch nicht
    // bewusst als Verkaufsexemplar markiert worden.
    if (array_key_exists('Zum Verkauf', $vals)) $vals['Zum Verkauf'] = 0;
    return $vals;
}

/** ID aus Such-Textfeld ermitteln, falls das versteckte ID-Feld leer ankommt: 1) Hidden-ID, 2) "(#ID)" im Text, 3) exakter Name. */
function resolve_lookup_id($table, $field, $idRaw, $textRaw) {
    global $conn;
    $id = (int)$idRaw;
    if ($id > 0) return $id;
    $text = trim((string)$textRaw);
    if ($text === '') return 0;
    if (preg_match('/\(#(\d+)\)\s*$/', $text, $m)) return (int)$m[1];
    [$t, $f] = lookup_ident($table, $field);
    $stmt = $conn->prepare("SELECT ID FROM $t WHERE $f = ? LIMIT 1");
    $stmt->bind_param('s', $text);
    $stmt->execute();
    $stmt->bind_result($foundId);
    $res = $stmt->fetch() ? (int)$foundId : 0;
    $stmt->close();
    return $res;
}

/** Legt einen Eintrag an und liefert die neue ID. */
function edit_insert(mysqli $conn, array $vals): int {
    $cols = array_map(fn($c) => "`$c`", array_keys($vals));
    $ph   = array_fill(0, count($vals), '?');
    $stmt = $conn->prepare('INSERT INTO `Sammlung` (' . implode(',', $cols) . ') VALUES (' . implode(',', $ph) . ')');
    $stmt->bind_param(edit_bind_types(), ...array_values($vals));
    $stmt->execute();
    return (int)$conn->insert_id;
}

const EDIT_EINKAUF_ABGEHAKT = ' Der Einkauf ist als übernommen markiert.';

/** Ändert den Eintrag $id. */
function edit_update(mysqli $conn, array $vals, int $id): void {
    $sets = array_map(fn($c) => "`$c` = ?", array_keys($vals));
    $stmt = $conn->prepare('UPDATE `Sammlung` SET ' . implode(', ', $sets) . ' WHERE `ID` = ?');
    $stmt->bind_param(edit_bind_types() . 'i', ...array_merge(array_values($vals), [$id]));
    $stmt->execute();
}

/** Größte Länge der Textfelder (Zeichen, wie in schema.sql); längere Eingaben würde die Datenbank stillschweigend abschneiden. */
const EDIT_MAX_LEN = ['Sonstiges Beschreibung' => 255, 'ISBN' => 32, 'Barcode' => 20, 'Link zu YouTube' => 255];

/**
 * Prüft die Eingaben vor dem Speichern und Duplizieren, damit nichts stillschweigend geleert oder gekürzt wird.
 * $vals = Ergebnis von edit_collect_values($post, …).
 * @return array<string,string> Spalte => Meldung (leer = alles in Ordnung)
 */
function edit_validate(array $post, array $vals): array {
    $f = [];
    foreach (EDIT_FIELDS as $col => $kind) {
        $name = str_replace(' ', '_', $col);
        $roh  = trim((string)($post[$name] ?? ''));
        $text = trim((string)($post[$name . '_text'] ?? ''));
        if ($col === 'Bezeichnung') {
            if (preg_match('/^\s*$/u', (string)$vals[$col])) $f[$col] = 'Bitte eine Bezeichnung eingeben.';
        } elseif (in_array($col, EDIT_LOOKUP_SEARCH_COLS, true)) {
            if ($vals[$col] === null && $text !== '') $f[$col] = '„' . $text . '“ gibt es nicht. Bitte aus den Vorschlägen wählen oder zuerst unter Einstellungen anlegen.';
        } elseif ($col === 'VerbautIn') {
            if ($vals[$col] === null && $text !== '') $f[$col] = 'Bitte den Eintrag aus den Vorschlägen wählen.';
        } elseif ($col === 'Jahr') {
            if ($vals[$col] === null && $roh !== '' && !preg_match('/^0+$/', $roh)) $f[$col] = '„' . $roh . '“ ist kein Jahr. Bitte vierstellig eingeben, z. B. 1985.';
        } elseif ($col === 'Einkaufspreis' || $col === 'Wert') {
            if ($vals[$col] === null && $roh !== '') $f[$col] = '„' . $roh . '“ ist kein gültiger Betrag. Bitte z. B. 12,50 eingeben.';
        } elseif ($kind === 'date') {
            if (datum_ungueltig($roh)) $f[$col] = '„' . $roh . '“ ist kein gültiges Datum. Bitte als TT.MM.JJJJ eingeben.';
        } elseif ($kind === 'number') {
            if ($roh !== '' && (!ctype_digit($roh) || (int)$roh > 65535)) $f[$col] = '„' . $roh . '“ ist keine gültige Anzahl.';
        } elseif (isset(EDIT_MAX_LEN[$col]) && mb_strlen((string)$vals[$col]) > EDIT_MAX_LEN[$col]) {
            $f[$col] = 'Zu lang: ' . mb_strlen((string)$vals[$col]) . ' Zeichen, möglich sind ' . EDIT_MAX_LEN[$col] . '.';
        }
    }
    return $f;
}

/**
 * Nicht gespeicherte Eingaben für die erneute Anzeige des Formulars: Bei Feldern mit Fehler steht wieder, was eingegeben wurde.
 * @return array{meldung:string,felder:array<string,string>,werte:array<string,mixed>,texte:array<string,string>}
 */
function edit_eingabe(string $meldung, array $post, array $vals, array $felder = []): array {
    $texte = [];   // sichtbarer Text der Suchfelder ohne gültige ID
    foreach ($felder as $col => $_) {
        $name = str_replace(' ', '_', $col);
        if (isset($post[$name . '_text'])) $texte[$col] = (string)$post[$name . '_text'];
        else $vals[$col] = (string)($post[$name] ?? '');
    }
    return ['meldung' => $meldung, 'felder' => $felder, 'werte' => $vals, 'texte' => $texte];
}

/**
 * Vorhandene Einträge, die zu einem neuen passen: gleicher Barcode oder gleiche Bezeichnung in derselben Kategorie
 * (Groß-/Kleinschreibung zählt nicht). Höchstens 10; nur ein Hinweis, Dubletten sind erlaubt.
 * @return list<array{ID:int,Bezeichnung:string,Kategorie:?string,gleich:string}>
 */
function edit_dubletten(mysqli $conn, array $vals): array {
    $bez     = trim((string)($vals['Bezeichnung'] ?? ''));
    $barcode = trim((string)($vals['Barcode'] ?? ''));
    $w = []; $types = ''; $args = [];
    if ($bez !== '')     { $w[] = '(S.`Bezeichnung` = ? AND S.`Kategorie` <=> ?)'; $types .= 'si'; array_push($args, $bez, $vals['Kategorie'] ?? null); }
    if ($barcode !== '') { $w[] = 'S.`Barcode` = ?'; $types .= 's'; $args[] = $barcode; }
    if (!$w) return [];
    $rows = db_select($conn, 'SELECT S.`ID`, S.`Bezeichnung`, S.`Barcode`, K.`Kategorie` FROM `Sammlung` S LEFT JOIN `Kategorie` K ON K.`ID` = S.`Kategorie`
        WHERE ' . implode(' OR ', $w) . ' ORDER BY S.`ID` LIMIT 10', $types, $args)->fetch_all(MYSQLI_ASSOC);
    return array_map(fn($r) => ['ID' => (int)$r['ID'], 'Bezeichnung' => (string)$r['Bezeichnung'], 'Kategorie' => $r['Kategorie'],
        'gleich' => $barcode !== '' && trim((string)$r['Barcode']) === $barcode ? 'gleicher Barcode' : 'gleiche Bezeichnung und Kategorie'], $rows);
}

/**
 * Legt einen Eintrag an und hakt den Einkauf ab, aus dem er übernommen wurde (Knopf „In Sammlung“, $einkaufId; 0 = keiner).
 * Beides zusammen oder gar nicht. @return array{0:int,1:bool} neue ID, Einkauf gefunden
 */
function edit_anlegen(mysqli $conn, array $vals, int $einkaufId): array {
    $conn->begin_transaction();
    try {
        $neu = edit_insert($conn, $vals);
        $da  = false;
        if ($einkaufId > 0 && db_select($conn, 'SELECT `ID` FROM `Einkauf` WHERE `ID` = ?', 'i', [$einkaufId])->fetch_row()) {
            $stmt = $conn->prepare('UPDATE `Einkauf` SET `DB_Eintrag_erstellt` = 1 WHERE `ID` = ?');
            $stmt->bind_param('i', $einkaufId);
            $stmt->execute();
            $da = true;
        }
        $conn->commit();
        return [$neu, $da];
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
}

/**
 * Verarbeitet das Formular (POST, außer IGDB): Speichern (neu oder ändern), „Speichern & Nächster“ und Duplizieren.
 * Prüft das CSRF-Token und leitet nach dem Speichern (mit Filter-Kontext und Meldung) zurück zu edit.php.
 * Kehrt nur zurück, wenn nichts gespeichert wurde: dann das Ergebnis von edit_eingabe(), damit edit.php das Formular
 * mit den Eingaben und der Meldung erneut zeigt.
 */
function edit_handle_post(mysqli $conn, int $id): array {
    if (!csrf_ok() && !same_origin_request()) require_post_csrf();   // bricht ab
    $vals   = edit_collect_values($_POST, 'resolve_lookup_id');
    $felder = edit_validate($_POST, $vals);
    if (!csrf_ok()) {   // eigene Seite, aber altes Token: inzwischen neu angemeldet (z. B. in einem anderen Tab)
        return edit_eingabe('Nicht gespeichert: Du hast dich inzwischen neu angemeldet. Die Eingaben sind noch da, bitte noch einmal speichern.', $_POST, $vals, $felder);
    }
    if ($felder) return edit_eingabe('Nicht gespeichert. Bitte prüfen:', $_POST, $vals, $felder);
    $postAction = $_POST['post_action'] ?? 'stay';    // 'stay' | 'next'
    $action     = $_POST['action']      ?? 'save';    // 'save' | 'dup' | 'dup_keepcost'
    $keep       = filter_keep_params($_POST);
    $einkaufId  = $id === 0 ? (int)($_POST['einkauf_id'] ?? 0) : 0;   // aus einkauf.php übernommen
    $abgehakt   = false;

    // Neuer Eintrag: vor dem Anlegen auf vorhandene hinweisen (nicht beim bewussten Duplizieren)
    if ($id === 0 && $action === 'save' && ($_POST['dubletten_ok'] ?? '') !== '1' && ($dubletten = edit_dubletten($conn, $vals))) {
        return ['dubletten' => $dubletten] + edit_eingabe('Noch nicht gespeichert: Das könnte es in der Sammlung schon geben.', $_POST, $vals);
    }

    try {
        if ($action === 'dup' || $action === 'dup_keepcost') {
            $dup = edit_duplicate_values($vals, $action);
            [$keep['id'], $abgehakt] = edit_anlegen($conn, $dup, $einkaufId);
            $keep['from'] = 'dup';
            flash_set('Als neuer Eintrag gespeichert: „' . $dup['Bezeichnung'] . '“.' . ($abgehakt ? EDIT_EINKAUF_ABGEHAKT : ''), 'success');
            header('Location: edit.php?' . http_build_query($keep));
            exit;
        }
        // Normales Speichern: INSERT (id==0) oder UPDATE (id>0)
        if ($id === 0) [$id, $abgehakt] = edit_anlegen($conn, $vals, $einkaufId);
        else edit_update($conn, $vals, $id);
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1452) throw $e;   // 1452 = Fremdschlüssel: gewählter Eintrag wurde inzwischen gelöscht
        return edit_eingabe('Nicht gespeichert: Eine Auswahl (z. B. Kategorie, Box oder „Gehört zu“) ist ungültig. Bitte neu wählen.', $_POST, $vals);
    }

    // „Speichern & Nächster“ springt weiter, sonst auf dem aktuellen Datensatz bleiben
    $nid = (int)($_POST['next_id'] ?? 0);
    $weiter = $postAction === 'next' && $nid > 0 && $nid !== $id;
    flash_set($weiter ? '„' . $vals['Bezeichnung'] . '“ gespeichert. Hier ist der nächste Eintrag.' : 'Gespeichert.' . ($abgehakt ? EDIT_EINKAUF_ABGEHAKT : ''), 'success');
    header('Location: edit.php?' . http_build_query(array_merge($keep, ['id' => $weiter ? $nid : $id])));
    exit;
}

/**
 * Datensatz für das Formular: bei id > 0 die Zeile aus Sammlung (oder null, wenn es sie nicht gibt), bei id = 0 ein leerer Eintrag,
 * vorbefüllt aus den GET-Parametern pf_* (z. B. aus einkauf.php übernommen).
 */
function edit_load_record(mysqli $conn, int $id, array $get): ?array {
    $data = [];
    if ($id > 0) {
        return db_select($conn, "SELECT * FROM `Sammlung` WHERE ID = ?", 'i', [$id])->fetch_assoc();
    }
    if ($id === 0) {
        $pfMap = [
            'pf_Bezeichnung'   => 'Bezeichnung',
            'pf_Kategorie'     => 'Kategorie',
            'pf_Verkaeufer'    => 'Verkäufer',
            'pf_Einkaufspreis' => 'Einkaufspreis',
            'pf_Wert'          => 'Wert',
            'pf_Einkaufsdatum' => 'Einkaufsdatum',
            'pf_Anzahl'        => 'Anzahl',
        ];
        foreach ($pfMap as $getKey => $col) {
            if (isset($get[$getKey]) && $get[$getKey] !== '') {
                $data[$col] = $get[$getKey];
            }
        }
    }
    return $data;
}

/**
 * Vorheriger, nächster, erster und letzter Eintrag der gefilterten, sortierten Liste (IDs oder null).
 * $f = Filterwerte für sammlung_filter_where(); Sortierung über sammlung_order_by() wie in index.php.
 * @return array{prev:?int,next:?int,first:?int,last:?int}
 */
function edit_neighbors(mysqli $conn, int $id, array $f, string $sort, string $dir): array {
    $order_by = sammlung_order_by($sort, $dir, ['s' => 'S', 'k' => 'K', 'm' => 'M', 'z' => 'Z', 'vp' => 'VP', 'st' => 'ST', 'bx' => 'BX']);

    // WHERE-Klausel (gemeinsam in inc_filter.php, mit Prepared Statements)
    $flt = sammlung_filter_where($f, ['s' => 'S', 'k' => 'K', 'm' => 'M']);

    // gleiche JOINs wie index.php
    $idres = db_select($conn, "
      SELECT S.ID
      FROM Sammlung S
      LEFT JOIN Kategorie   K  ON S.Kategorie   = K.ID
      LEFT JOIN Material    M  ON S.Material    = M.ID
      LEFT JOIN Zustand     Z  ON S.Zustand     = Z.ID
      LEFT JOIN Verpackung  VP ON S.Verpackung  = VP.ID
      LEFT JOIN Standort    ST ON S.Standort    = ST.ID
      LEFT JOIN Box         BX ON S.Box         = BX.ID
      {$flt['sql']}
      ORDER BY $order_by
    ", $flt['types'], $flt['values']);
    $ids = array_column($idres->fetch_all(MYSQLI_ASSOC), 'ID');

    $out = ['prev' => null, 'next' => null, 'first' => null, 'last' => null];
    if ($ids) {
        $out['first'] = $ids[0];
        $out['last']  = $ids[count($ids) - 1];
        $pos = array_search($id, $ids); // nicht strict
        if ($pos !== false) {
            $out['prev'] = $ids[$pos - 1] ?? null;
            $out['next'] = $ids[$pos + 1] ?? null;
        }
    }
    return $out;
}

/* ---- Hilfen für die Ausgabe der Auswahlfelder (inc_edit_form.php) ---- */

function get_options($table, $field, $selected='') {
    global $conn;
    [$t, $f] = lookup_ident($table, $field);
    $opts = "<option value=''>— unbekannt —</option>\n";
    $order = ($table === 'Box') ? box_sort_sql($t) . ", $f" : $f;   // Box: natürliche Reihenfolge
    $res  = $conn->query("SELECT ID, $f FROM $t ORDER BY $order");
    while ($r = $res->fetch_assoc()) {
        $sel = ($r['ID'] == $selected) ? ' selected' : '';
        $opts .= "<option value=\"{$r['ID']}\"{$sel}>"
               . htmlspecialchars($r[$field] ?? '') . "</option>\n";
    }
    return $opts;
}

// Suchfeld mit Vorschlagsliste (assets/typeahead.js, Vorschläge aus api_lookup.php) statt eines Feldes mit allen Werten.
// Das versteckte ID-Feld trägt die Auswahl; ohne JavaScript oder bei geändertem Text löst der Server den exakt getippten
// Namen beim Speichern selbst auf (resolve_lookup_id).
function lookup_api_key(string $table): string {
    return ['Verkäufer' => 'verkaeufer'][$table] ?? strtolower($table);
}
function render_lookup_search($htmlName, $table, $field, $selectedId, $inputId = '', $rohText = null) {   // $rohText = eingegebener Text ohne Treffer
    global $conn;
    [$t, $f] = lookup_ident($table, $field);
    $selectedId = (int)$selectedId;
    $curLabel = '';
    if ($selectedId > 0) {
        $lr = db_select($conn, "SELECT $f FROM $t WHERE ID = ?", 'i', [$selectedId])->fetch_row();
        if ($lr) $curLabel = (string)$lr[0];
    }
    if ($rohText !== null) $curLabel = (string)$rohText;
    echo '<input type="text"' . ($inputId !== '' ? ' id="' . htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8') . '"' : '') . ' name="' . $htmlName . '_text" class="lookup-search ta-input" autocomplete="off"'
       . ' placeholder="Tippen zum Suchen…"'
       . ' value="' . htmlspecialchars($curLabel, ENT_QUOTES, 'UTF-8') . '"'
       . ' data-ta="' . lookup_api_key($table) . '" data-ta-hidden="' . $htmlName . '_hidden">';
    echo '<input type="hidden" name="' . $htmlName . '" id="' . $htmlName . '_hidden" value="' . $selectedId . '">';
}
