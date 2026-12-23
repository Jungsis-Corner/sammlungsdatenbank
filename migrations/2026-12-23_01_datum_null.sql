-- Migration D12, Teil 1: Datum 0000-00-00 zu NULL
-- ============================================================================
-- Alte Zeilen speichern „kein Datum“ als 0000-00-00, neue (seit Paket 4) als NULL. Die App zeigt beides gleich an.
-- Danach gibt es nur noch NULL. Betroffen: Sammlung (Einkaufsdatum, Getestet am) und Einkauf (Bestell-, Liefer-, Kickstarter-Datum).
--
-- VORHER: Dump per phpMyAdmin. Kein Wartungsmodus, kein neuer Code nötig. Wiederholbar: Ein zweiter Lauf findet nichts mehr.
-- Keine bak_-Tabelle: 0000-00-00 enthält keine Information, die verloren gehen könnte. Geaendert_am bleibt unverändert.
-- CAST(... AS CHAR), damit der Vergleich auch im strikten SQL-Modus läuft.
-- ============================================================================

UPDATE `Sammlung` SET `Einkaufsdatum` = NULL, `Geaendert_am` = `Geaendert_am` WHERE CAST(`Einkaufsdatum` AS CHAR) = '0000-00-00';
UPDATE `Sammlung` SET `Getestet am` = NULL, `Geaendert_am` = `Geaendert_am` WHERE CAST(`Getestet am` AS CHAR) = '0000-00-00';
UPDATE `Einkauf` SET `Bestelldatum` = NULL, `Geaendert_am` = `Geaendert_am` WHERE CAST(`Bestelldatum` AS CHAR) = '0000-00-00';
UPDATE `Einkauf` SET `Lieferdatum` = NULL, `Geaendert_am` = `Geaendert_am` WHERE CAST(`Lieferdatum` AS CHAR) = '0000-00-00';
UPDATE `Einkauf` SET `Kickstarter_Lieferdatum` = NULL, `Geaendert_am` = `Geaendert_am` WHERE CAST(`Kickstarter_Lieferdatum` AS CHAR) = '0000-00-00';

INSERT IGNORE INTO `schema_migrations` (`Dateiname`) VALUES ('2026-12-23_01_datum_null.sql');

-- ---------------------------------------------------------------------------
-- Kontrolle: Beide Zeilen sollten in der Spalte Status "OK" zeigen.
-- ---------------------------------------------------------------------------
SELECT 'Sammlung: Datum 0000-00-00 übrig' AS Pruefung, 0 AS erwartet, COUNT(*) AS ist, IF(COUNT(*) = 0, 'OK', 'PRÜFEN') AS Status
  FROM `Sammlung` WHERE CAST(`Einkaufsdatum` AS CHAR) = '0000-00-00' OR CAST(`Getestet am` AS CHAR) = '0000-00-00'
UNION ALL
SELECT 'Einkauf: Datum 0000-00-00 übrig', 0, COUNT(*), IF(COUNT(*) = 0, 'OK', 'PRÜFEN')
  FROM `Einkauf` WHERE CAST(`Bestelldatum` AS CHAR) = '0000-00-00' OR CAST(`Lieferdatum` AS CHAR) = '0000-00-00' OR CAST(`Kickstarter_Lieferdatum` AS CHAR) = '0000-00-00';

-- DOWN: nicht nötig, die App behandelt NULL und 0000-00-00 gleich. Den alten Stand stellt nur der Dump her.
