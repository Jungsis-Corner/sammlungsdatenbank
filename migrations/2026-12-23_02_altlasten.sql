-- Migration D12, Teil 2: Altspalten und Sicherungstabellen entfernen
-- ============================================================================
-- ACHTUNG: LÖSCHT DATEN und lässt sich nur über den Dump zurücknehmen.
--
-- Entfernt werden
--   - sechs Spalten des alten Häkchen-Modells in Sammlung. Die App benutzt seit Langem andere Spalten (diese BLEIBEN):
--       Originalverpackung                    -> `Verpackung Status`
--       Anleitung                             -> `Anleitung Status`
--       Datenträger vorhanden                 -> `Datenträger Status`
--       Datentraegertest, Testergebnis        -> `Getestet Status`
--       Testdatum                             -> `Getestet am`
--   - Kategorie.Spiele (ersetzt durch Kategorie.Ebene = 'spiele')
--   - die Sicherungstabellen bak_* der Migrationen vom Oktober 2026
--
-- VORHER: 1. vollständiger Dump per phpMyAdmin (alle Tabellen, Struktur und Daten), Datei auf dem Rechner prüfen und aufheben.
--         2. Code dieser Version hochladen (manage_kategorie.php, export.php). Der alte Code speichert Kategorien danach nicht mehr.
-- Kein Wartungsmodus nötig. Wiederholbar: Was schon fehlt, wird übersprungen.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Spalten entfernen (nur vorhandene; Geaendert_am bleibt unverändert)
-- ---------------------------------------------------------------------------
SET @sql = (SELECT CONCAT('ALTER TABLE `Sammlung` ', GROUP_CONCAT(CONCAT('DROP COLUMN `', COLUMN_NAME, '`') SEPARATOR ', '))
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Sammlung'
    AND COLUMN_NAME IN ('Originalverpackung', 'Anleitung', 'Datenträger vorhanden', 'Datentraegertest', 'Testdatum', 'Testergebnis'));
SET @sql = COALESCE(@sql, 'DO 0');
PREPARE d12 FROM @sql;
EXECUTE d12;
DEALLOCATE PREPARE d12;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Kategorie' AND COLUMN_NAME = 'Spiele') = 1,
  'ALTER TABLE `Kategorie` DROP COLUMN `Spiele`', 'DO 0');
PREPARE d12 FROM @sql;
EXECUTE d12;
DEALLOCATE PREPARE d12;

-- ---------------------------------------------------------------------------
-- 2. Sicherungstabellen entfernen
-- ---------------------------------------------------------------------------
DROP TABLE IF EXISTS `bak_d3_sammlung`, `bak_d3_einkauf`, `bak_d3_lookup_del`, `bak_d6_geld`, `bak_d9_kategorie`, `bak_b2_bild`;

-- ---------------------------------------------------------------------------
-- 3. Eintrag in schema_migrations
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `schema_migrations` (`Dateiname`) VALUES ('2026-12-23_02_altlasten.sql');

-- ---------------------------------------------------------------------------
-- Kontrolle: Alle Zeilen sollten in der Spalte Status "OK" zeigen.
-- ---------------------------------------------------------------------------
SELECT c.Pruefung, c.erwartet, c.ist, IF(c.erwartet = c.ist, 'OK', 'PRÜFEN') AS Status FROM (
  SELECT 'Altspalten übrig' AS Pruefung, 0 AS erwartet, (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
     AND ((TABLE_NAME = 'Sammlung' AND COLUMN_NAME IN ('Originalverpackung', 'Anleitung', 'Datenträger vorhanden', 'Datentraegertest', 'Testdatum', 'Testergebnis'))
       OR (TABLE_NAME = 'Kategorie' AND COLUMN_NAME = 'Spiele'))) AS ist, 1 AS o
  UNION ALL
  SELECT 'Aktuelle Spalten vorhanden', 5, (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'Sammlung'
     AND COLUMN_NAME IN ('Verpackung Status', 'Anleitung Status', 'Datenträger Status', 'Getestet am', 'Getestet Status')), 2
  UNION ALL
  SELECT 'Sicherungstabellen übrig', 0, (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'bak\_%'), 3
) c ORDER BY c.o;

-- DOWN: nicht möglich, die Daten sind gelöscht. Den alten Stand stellt nur der Dump her.
