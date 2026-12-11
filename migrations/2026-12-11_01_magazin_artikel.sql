-- Migration: Zeitschriftenindex (Retro Gamer, RETURN) mit der Sammlung verknüpfen
-- ============================================================================
-- Legt drei neue Tabellen an (rein additiv, `Sammlung` bleibt unverändert):
--   Magazin_Artikel   ein Eintrag je Artikel und Heft (Quelle: Heftindex Retro Gamer, Fan-Archiv RETURN)
--   Sammlung_Artikel  Verknüpfung Sammlungseintrag <-> Artikel (Status: automatisch, vorschlag, bestaetigt, abgelehnt)
--   Magazin_Heft      je Magazin und Ausgabe ein Eintrag; SammlungID zeigt auf das Heft in der Sammlung (kann leer sein)
--
-- Die Artikeldaten selbst (Abo-Inhalt / Fan-Archiv) stehen NICHT im Repo. Sie entstehen lokal mit tools/magazin_import.py
-- und werden danach in phpMyAdmin eingespielt; anschließend den Abgleich in magazin_pruefung.php starten.
--
-- VORHER: Dump per phpMyAdmin. Kein Wartungsmodus nötig (der alte Code kennt die Tabellen nicht).
-- Reihenfolge: Migration -> Code hochladen -> Importdatei einspielen -> Abgleich starten.
-- Wiederholbar: IF NOT EXISTS, INSERT IGNORE.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `Magazin_Artikel` (
  `ID` int NOT NULL AUTO_INCREMENT,
  `Magazin` enum('retrogamer','return') NOT NULL,
  `Titel` varchar(255) NOT NULL,
  `TitelNorm` varchar(255) NOT NULL DEFAULT '',
  `Plattform` varchar(60) DEFAULT NULL COMMENT 'RETURN: System aus der Klammer hinter dem Titel',
  `Rubrik` varchar(80) NOT NULL,
  `RubrikOriginal` varchar(80) NOT NULL,
  `Typ` enum('spiel','hardware','sonstiges','offen') NOT NULL DEFAULT 'offen',
  `Ausgabe` varchar(20) NOT NULL,
  `AusgabeSort` int NOT NULL DEFAULT 0,
  `Startseite` varchar(12) DEFAULT NULL,
  `Seiten` varchar(12) DEFAULT NULL,
  `Autor` varchar(10) DEFAULT NULL,
  `Bestelllink` varchar(255) DEFAULT NULL,
  `NurPruefung` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Serie, Sammelartikel, Firmenportrait: nie automatisch verknüpfen',
  `Schluessel` char(40) NOT NULL,
  `Importiert_am` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`ID`),
  UNIQUE KEY `uq_magazin_artikel_schluessel` (`Schluessel`),
  KEY `idx_magazin_artikel_norm` (`TitelNorm`),
  KEY `idx_magazin_artikel_ausgabe` (`Magazin`, `AusgabeSort`),
  KEY `idx_magazin_artikel_typ` (`Typ`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `Sammlung_Artikel` (
  `SammlungID` int NOT NULL,
  `ArtikelID` int NOT NULL,
  `Status` enum('automatisch','vorschlag','bestaetigt','abgelehnt') NOT NULL DEFAULT 'vorschlag',
  `Trefferwert` tinyint unsigned NOT NULL DEFAULT 0,
  `Geaendert_am` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`SammlungID`, `ArtikelID`),
  KEY `idx_sammlung_artikel_artikel` (`ArtikelID`),
  KEY `idx_sammlung_artikel_status` (`Status`),
  CONSTRAINT `fk_sammlung_artikel_sammlung` FOREIGN KEY (`SammlungID`) REFERENCES `Sammlung` (`ID`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sammlung_artikel_artikel` FOREIGN KEY (`ArtikelID`) REFERENCES `Magazin_Artikel` (`ID`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `Magazin_Heft` (
  `ID` int NOT NULL AUTO_INCREMENT,
  `Magazin` enum('retrogamer','return') NOT NULL,
  `Ausgabe` varchar(20) NOT NULL,
  `SammlungID` int DEFAULT NULL COMMENT 'Das Heft in der Sammlung (leer = nicht vorhanden)',
  PRIMARY KEY (`ID`),
  UNIQUE KEY `uq_magazin_heft` (`Magazin`, `Ausgabe`),
  KEY `idx_magazin_heft_sammlung` (`SammlungID`),
  CONSTRAINT `fk_magazin_heft_sammlung` FOREIGN KEY (`SammlungID`) REFERENCES `Sammlung` (`ID`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO `schema_migrations` (`Dateiname`) VALUES ('2026-12-11_01_magazin_artikel.sql');

-- ---------------------------------------------------------------------------
-- Kontrolle (erwartet: 3 Tabellen, Migration eingetragen)
-- ---------------------------------------------------------------------------
-- Ohne information_schema (liefert auf dem Strato-Server 0 und mit UNION einen Fehler). Fehlt eine Tabelle, bricht die Abfrage mit "Table doesn't exist" ab.
SELECT 'Magazin_Artikel' AS Tabelle, COUNT(*) AS Zeilen, 'OK (Tabelle vorhanden)' AS Ergebnis FROM `Magazin_Artikel`
UNION ALL SELECT 'Sammlung_Artikel', COUNT(*), 'OK (Tabelle vorhanden)' FROM `Sammlung_Artikel`
UNION ALL SELECT 'Magazin_Heft', COUNT(*), 'OK (Tabelle vorhanden)' FROM `Magazin_Heft`;

SELECT 'Migration eingetragen' AS Pruefung, COUNT(*) AS Anzahl, IF(COUNT(*) = 1, 'OK', 'FEHLER') AS Ergebnis
  FROM `schema_migrations` WHERE `Dateiname` = '2026-12-11_01_magazin_artikel.sql';

-- ---------------------------------------------------------------------------
-- DOWN (Rückbau): Zeilen ohne "-- " ausführen. Löscht die Zeitschriftendaten samt Verknüpfungen (Sammlung bleibt unberührt).
-- ---------------------------------------------------------------------------
-- DROP TABLE IF EXISTS `Sammlung_Artikel`;
-- DROP TABLE IF EXISTS `Magazin_Heft`;
-- DROP TABLE IF EXISTS `Magazin_Artikel`;
-- DELETE FROM `schema_migrations` WHERE `Dateiname` = '2026-12-11_01_magazin_artikel.sql';
