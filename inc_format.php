<?php
/**
 * Geldbeträge: Eingabe parsen und Ausgabe formatieren (Spalten DECIMAL(10,2)).
 */

/**
 * Liest einen Betrag aus Benutzereingabe. Akzeptiert Komma oder Punkt als Dezimaltrenner,
 * Punkt als Tausendertrenner ("1.234,50"), Leerzeichen und "€".
 * Liefert "1234.50" (für DECIMAL) oder null bei leerer/ungültiger Eingabe, negativen Werten
 * und Beträgen über 99.999.999,99.
 */
function parse_decimal($v): ?string {
    $s = str_replace(["\xC2\xA0", ' ', "\t", '€'], '', trim((string)$v));
    if ($s === '') return null;
    if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $s)) {
        $s = str_replace('.', '', $s);                 // 1.234,50 / 1.234
    }
    if (!preg_match('/^(\d{1,8})(?:[.,](\d{1,2}))?$/', $s, $m)) return null;
    return $m[1] . '.' . str_pad($m[2] ?? '0', 2, '0');
}

/** "12.50" aus der Datenbank -> "12,50" (Formularfelder, CSV). Leer bei NULL/leer. */
function fmt_dec($v): string {
    if ($v === null || $v === '' || !is_numeric($v)) return '';
    return number_format((float)$v, 2, ',', '.');
}

/** "12.50" aus der Datenbank -> "12,50 €" (Anzeige). Leer bei NULL/leer. */
function fmt_eur($v): string {
    $s = fmt_dec($v);
    return $s === '' ? '' : $s . ' €';
}

/**
 * Liest ein Datum als TT.MM.JJJJ oder JJJJ-MM-TT und liefert JJJJ-MM-TT. Leer, 0000-00-00, unmögliche Tage (31.02.)
 * und Jahre außerhalb 1900 bis 2100 ergeben null. Kein strtotime(): das liest "1.5.20" als Uhrzeit.
 */
function parse_datum($v): ?string {
    $s = trim((string)$v);
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m))     { [$j, $mo, $t] = [(int)$m[3], (int)$m[2], (int)$m[1]]; }
    elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m))       { [$j, $mo, $t] = [(int)$m[1], (int)$m[2], (int)$m[3]]; }
    else return null;
    if ($j < 1900 || $j > 2100 || !checkdate($mo, $t, $j)) return null;
    return sprintf('%04d-%02d-%02d', $j, $mo, $t);
}

/** true, wenn etwas eingegeben wurde, das kein gültiges Datum ist (leer und 0000-00-00 gelten als „kein Datum“). */
function datum_ungueltig($v): bool {
    $s = trim((string)$v);
    return $s !== '' && $s !== '0000-00-00' && parse_datum($s) === null;
}
