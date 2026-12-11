#!/usr/bin/env python3
"""
Zeitschriftenindex für die Sammlungsdatenbank aufbereiten (nur lokal ausführen, nicht auf den Server legen).

Liest
  - den gespeicherten Heftindex der Retro Gamer (HTML, Tabelle mit 7 Spalten je Zeile) und
  - das RETURN-Archiv (RETURN_ARCHIV.xls, 7 Blätter; braucht das Python-Paket xlrd),
und schreibt eine SQL-Datei mit INSERT-Anweisungen für die Tabelle `Magazin_Artikel`
(Migration 2026-12-11_01_magazin_artikel.sql). Die Datei wird danach in phpMyAdmin eingespielt;
den Abgleich mit der Sammlung startet man anschließend in magazin_pruefung.php.

Die Daten sind Abo-Inhalt bzw. Fan-Archiv: weder die Quelldateien noch die erzeugte SQL-Datei gehören ins Repo
(Standardausgabe liegt in var/, das in .gitignore steht).

Aufruf:
  python3 tools/magazin_import.py --html "Artikelindex Retro Gamer _ Retro Gamer.html" --xls RETURN_ARCHIV.xls
  optional: --ausgabe var/magazin_import.sql   --xlrd-pfad <Ordner mit xlrd>   --nur retrogamer|return

Wiederholbar: Jeder Artikel hat einen Schlüssel (SHA-1 aus Magazin, Titel, Rubrik, Ausgabe, Startseite);
ein erneuter Import ändert vorhandene Zeilen und fügt neue hinzu. Verknüpfungen mit der Sammlung bleiben erhalten.
"""
import argparse, collections, hashlib, html, os, re, sys

# ---------------------------------------------------------------- Rubriken
# Schlüssel = Rubrikname in Kleinbuchstaben ohne Leer-/Trennzeichen; Wert = (Anzeigename, Typ, nur_pruefung)
def _k(s):
    return re.sub(r'[\s\-_/.…,]+', '', s.lower())

_RUBRIKEN = [
    # Spiele
    ('Retro-Revival', 'spiel', 0, ['Retro-Revival', 'Retro Revival', 'Retro Revial', 'Retro-Revial']),
    ('Making Of', 'spiel', 0, ['Making Of', 'Making of']),
    ('Klassiker-Check', 'spiel', 0, ['Klassiker-Check', 'Klassker Check']),
    ('Unkonvertierte', 'spiel', 0, ['Unkonvertierte', 'Die Unkonvertierten']),
    ('Homebrew', 'spiel', 0, ['Homebrew']),
    ('Import-Spiele', 'spiel', 0, ['Import-Spiele']),
    ('Licence to thrill', 'spiel', 0, ['Licence to thrill']),
    ('Verlorene Spiele', 'spiel', 0, ['Verlorene Spiele', 'Vergessene Spiele', 'Nie erschienen']),
    ('Konversionskönige', 'spiel', 0, ['Konversionskönige']),
    ('Das musst du spielen', 'spiel', 0, ['Das musst du spielen']),
    # Hardware
    ('Hardware/Plattform', 'hardware', 0, ['Hardware/Plattform', 'Plattform', 'Plattform-Check']),
    ('Peripherie-Parade', 'hardware', 0, ['Peripherie-Parade']),
    ('Retro-Joystick', 'hardware', 0, ['Retro-Joystick']),
    ('Retro-Gadgets', 'hardware', 0, ['Retro-Gadgets', 'Retro Gadgets']),
    # nie verknüpfen (Beilagen, Meinung, Werbung …)
    ('Titel', 'sonstiges', 0, ['Titel', 'Aufmacher']),
    ('Abo-Beilage', 'sonstiges', 0, ['Abo-Beilage', 'Kunstdruck (abo-exklusiv)']),
    ('Advertorial', 'sonstiges', 0, ['Advertorial']),
    ('Expertenwissen', 'sonstiges', 0, ['Expertenwissen', 'Expertenwssen', 'Exptertenwissen', 'Expertenguide', 'Emulator-Guide']),
    ('Retro-Szene', 'sonstiges', 0, ['Retro-Szene']),
    ('Umfrage', 'sonstiges', 0, ['Umfrage', 'Leser-Tests', 'Eigenzeugs']),
    ('Buchbesprechung', 'sonstiges', 0, ['Buch-Rezension', 'Buchrezension', 'Buch-Auszug']),
    # Firmen, Serien, Sammelartikel: nur über die Prüfliste
    ('Firmen-Archive', 'sonstiges', 1, ['Firmen-Archive', 'Firmenarchive', 'Studioprofil']),
]
RUBRIK_MAP = {}
for _name, _typ, _np, _alias in _RUBRIKEN:
    for _a in _alias:
        RUBRIK_MAP[_k(_a)] = (_name, _typ, _np)

def rubrik_rg(original):
    """Einheitlicher Name, Typ und Prüf-Merker einer Retro-Gamer-Rubrik (unbekannte bleiben, Typ 'offen')."""
    r = RUBRIK_MAP.get(_k(original))
    return r if r else (original, 'offen', 0)

# RETURN: Spaltenüberschrift (bereinigt) -> (Rubrik, Typ)
RETURN_SPALTEN = {
    'GAMES': {'crossover': ('Crossover', 'spiel'), 'reviewspecial': ('Review/Special', 'spiel'),
              'neueretrogames': ('Neue Retrogames', 'spiel'), 'tagebuchvonjohesse': ('Tagebuch', 'spiel')},
    'PLATTFORMEN': {'bestegames': ('Beste Games', 'hardware'), 'seltenegames': ('Seltene Games', 'hardware'),
                    'returntoplay': ('Return to Play', 'hardware'), 'plattformbericht': ('Plattform-Bericht', 'hardware'),
                    'neuehardware': ('Neue Hardware', 'hardware'), 'softwarewettbewerbe': ('Software-Wettbewerbe', 'sonstiges')},
}
RETURN_EINSPALTIG = {'HARDWARE': ('Hardware', 'hardware', 0), 'FIRMEN': ('Firmen', 'sonstiges', 1), 'THEMEN': ('Themen', 'sonstiges', 0),
                     'PERSONEN': ('Personen', 'sonstiges', 0), 'ARCADES & MUSEEN': ('Arcades und Museen', 'sonstiges', 0)}

# RETURN: System in Klammern am Titelende
SYSTEME = {
    'c64': 'C64', 'c16': 'C16', 'plus4': 'Plus/4', 'c264': 'C264', 'vc20': 'VC20', 'amiga': 'Amiga', 'cpc': 'Amstrad CPC', 'zx': 'ZX Spectrum',
    'md': 'Mega Drive', 'pc': 'PC', 'gb': 'Game Boy', 'gbc': 'Game Boy Color', 'gba': 'Game Boy Advance', 'dc': 'Dreamcast', 'lynx': 'Lynx',
    'atarixlxe': 'Atari XL/XE', 'xlxe': 'Atari XL/XE', 'atari800xexl': 'Atari XL/XE', 'atari130xe': 'Atari XL/XE', 'atarist': 'Atari ST',
    'st': 'Atari ST', 'atariste': 'Atari ST', 'atarifalcon': 'Atari Falcon', 'atari7800': 'Atari 7800', 'nes': 'NES', 'snes': 'SNES',
    'sms': 'Master System', 'msx': 'MSX', 'jaguar': 'Jaguar', 'intellivision': 'Intellivision', 'switch': 'Switch', 'ps4': 'PS4',
    'ps5': 'PS5', 'xbox': 'Xbox', 'vcs': 'Atari VCS', 'pcengine': 'PC Engine', 'pcenginecd': 'PC Engine CD', 'pcecd': 'PC Engine CD',
    'sinclairql': 'Sinclair QL', 'wataraSupervision'.lower(): 'Watara Supervision', 'egg': 'EGG',
}
SYSTEM_MERKER = {'serie', 'diverse'}   # kein System, sondern ein Hinweis: nur über die Prüfliste

def titel_und_system(titel):
    """'Cool Spot (MD)' -> ('Cool Spot', 'Mega Drive', 0); '… (Serie)' -> (…, None, 1); unbekannte Klammer bleibt im Titel."""
    m = re.search(r'\s*\(([^()]+)\)\s*$', titel)
    if not m:
        return titel, None, 0
    inhalt = m.group(1).strip()
    if _k(inhalt) in SYSTEM_MERKER:
        return titel[:m.start()].strip(), None, 1
    teile = [t for t in re.split(r'[/,]', inhalt) if t.strip()]
    namen = []
    for t in teile:
        n = SYSTEME.get(re.sub(r'[\s/.\-]+', '', t.lower()))
        if n is None:
            return titel, None, 0
        if n not in namen:
            namen.append(n)
    if not namen:
        return titel, None, 0
    return titel[:m.start()].strip(), ', '.join(namen), 0

def sammelartikel(titel):
    """Mehrere Titel in einer Zeile oder Firmen-/Themenartikel: nie automatisch verknüpfen."""
    return bool(re.search(r'\s(&|/|und)\s', titel))

# ---------------------------------------------------------------- Ausgaben
def sort_rg(ausgabe):
    m = re.match(r'^(\d{4})-(\d)(?:\s+Jahrbuch)?$', ausgabe)
    if m:
        return int(m.group(1)) * 100 + int(m.group(2)) + (60 if 'Jahrbuch' in ausgabe else 0)
    m = re.match(r'^(\d{4})-SH(\d*)$', ausgabe)
    if m:
        return int(m.group(1)) * 100 + 50 + (int(m.group(2)) if m.group(2) else 0)
    return 0

def ausgabe_return(wert):
    """'60.0' -> '60', 'SH 4' -> 'SH 4', '22\\nSH 1\\n' wird vorher geteilt."""
    w = str(wert).strip()
    if re.fullmatch(r'\d+(\.0+)?', w):
        return str(int(float(w)))
    m = re.fullmatch(r'SH\s*(\d+)', w, re.I)
    if m:
        return 'SH ' + m.group(1)
    return w

def sort_return(ausgabe):
    if ausgabe.isdigit():
        return int(ausgabe)
    m = re.fullmatch(r'SH (\d+)', ausgabe)
    return 1000 + int(m.group(1)) if m else 0

# ---------------------------------------------------------------- Einlesen
def fix_zeichensatz(s):
    """HTML-Entities auflösen; UTF-8, das als Latin-1/CP1252 gelesen wurde, zurückwandeln."""
    s = html.unescape(s)
    for enc in ('latin-1', 'cp1252'):
        try:
            return s.encode(enc).decode('utf-8')
        except (UnicodeEncodeError, UnicodeDecodeError):
            continue
    return s

def lese_retrogamer(pfad):
    h = open(pfad, encoding='utf-8', errors='replace').read()
    zeilen = re.findall(r'<tr data-row_id="\d+"[^>]*>\s*(.*?)</tr>', h, re.S)
    out = []
    for z in zeilen:
        tds = re.findall(r'<td>(.*?)</td>', z, re.S)
        if len(tds) != 7:
            continue
        link = re.search(r'href="([^"]+)"', tds[6])
        td = [fix_zeichensatz(re.sub(r'<[^>]+>', '', x)).strip() for x in tds]
        titel, rub_orig, ausgabe, start, seiten, autor = td[:6]
        if not titel or not ausgabe:
            continue
        rub, typ, np_ = rubrik_rg(rub_orig)
        out.append({
            'Magazin': 'retrogamer', 'Titel': titel[:255], 'Plattform': None, 'Rubrik': rub, 'RubrikOriginal': rub_orig,
            'Typ': typ, 'Ausgabe': ausgabe, 'AusgabeSort': sort_rg(ausgabe), 'Startseite': start or None, 'Seiten': seiten or None,
            'Autor': autor or None, 'Bestelllink': html.unescape(link.group(1))[:255] if link else None,
            'NurPruefung': 1 if (np_ or sammelartikel(titel)) else 0,
        })
    return out

def lese_return(pfad, xlrd_pfad):
    if xlrd_pfad:
        sys.path.insert(0, xlrd_pfad)
    import xlrd
    wb = xlrd.open_workbook(pfad)
    out = []
    for blatt in wb.sheets():
        name = blatt.name
        if name == 'GAMES' or name == 'PLATTFORMEN':
            kopf = {}
            for r in range(blatt.nrows):
                if _k(str(blatt.row(r)[0].value)) in ('games', 'plattform'):
                    kopf = {c: RETURN_SPALTEN[name].get(_k(str(blatt.cell_value(r, c)).replace('-', '')))
                            for c in range(1, blatt.ncols)}
                    start = r + 1
                    break
            else:
                raise SystemExit('Kopfzeile in Blatt %s nicht gefunden' % name)
            spalten = {c: v for c, v in kopf.items() if v}
        else:
            if name not in RETURN_EINSPALTIG:
                continue
            start = 3
            spalten = {1: RETURN_EINSPALTIG[name][:2]}
        for r in range(start, blatt.nrows):
            row = blatt.row(r)
            t = row[0].value
            if t == '':
                continue
            titel_roh = str(int(t)) if isinstance(t, float) else str(t).strip()
            titel_roh = re.sub(r'\s+', ' ', titel_roh).strip()
            if not titel_roh:
                continue
            titel, system, merker = titel_und_system(titel_roh)
            for c, (rubrik, typ) in spalten.items():
                if c >= len(row) or row[c].value == '':
                    continue
                for teil in str(row[c].value).split('\n'):
                    if not teil.strip():
                        continue
                    ausg = ausgabe_return(teil)
                    np_ = merker or (RETURN_EINSPALTIG.get(name, ('', '', 0))[2]) or (1 if sammelartikel(titel) else 0)
                    out.append({
                        'Magazin': 'return', 'Titel': titel[:255], 'Plattform': system, 'Rubrik': rubrik, 'RubrikOriginal': rubrik,
                        'Typ': typ, 'Ausgabe': ausg, 'AusgabeSort': sort_return(ausg), 'Startseite': None, 'Seiten': None,
                        'Autor': None, 'Bestelllink': None, 'NurPruefung': 1 if np_ else 0,
                    })
    return out

# ---------------------------------------------------------------- Ausgabe
def schluessel(a, zaehler):
    roh = '|'.join([a['Magazin'], a['Titel'], a['Plattform'] or '', a['RubrikOriginal'], a['Ausgabe'], a['Startseite'] or ''])
    zaehler[roh] += 1
    if zaehler[roh] > 1:
        roh += '|#%d' % zaehler[roh]   # derselbe Eintrag zweimal im Index
    return hashlib.sha1(roh.encode('utf-8')).hexdigest()

def sql_wert(v):
    if v is None:
        return 'NULL'
    if isinstance(v, int):
        return str(v)
    return "'" + str(v).replace('\\', '\\\\').replace("'", "''").replace('\0', '') + "'"

SPALTEN = ['Magazin', 'Titel', 'Plattform', 'Rubrik', 'RubrikOriginal', 'Typ', 'Ausgabe', 'AusgabeSort', 'Startseite',
           'Seiten', 'Autor', 'Bestelllink', 'NurPruefung', 'Schluessel']

def schreibe_sql(artikel, pfad):
    zaehler = collections.Counter()
    for a in artikel:
        a['Schluessel'] = schluessel(a, zaehler)
    os.makedirs(os.path.dirname(os.path.abspath(pfad)), exist_ok=True)
    with open(pfad, 'w', encoding='utf-8', newline='\n') as f:
        f.write('-- Zeitschriftenindex (erzeugt von tools/magazin_import.py) – Abo-Inhalt/Fan-Archiv, nicht ins Repo!\n')
        f.write("SET NAMES utf8mb4;\n\n")
        for i in range(0, len(artikel), 200):
            teil = artikel[i:i + 200]
            f.write('INSERT INTO `Magazin_Artikel` (' + ', '.join('`%s`' % c for c in SPALTEN) + ') VALUES\n')
            f.write(',\n'.join('(' + ', '.join(sql_wert(a[c]) for c in SPALTEN) + ')' for a in teil))
            f.write('\nON DUPLICATE KEY UPDATE `TitelNorm` = IF(`Titel` <> VALUES(`Titel`), \'\', `TitelNorm`), `Titel` = VALUES(`Titel`), '
                    '`Plattform` = VALUES(`Plattform`), `Rubrik` = VALUES(`Rubrik`), `Typ` = VALUES(`Typ`), `AusgabeSort` = VALUES(`AusgabeSort`), '
                    '`Seiten` = VALUES(`Seiten`), `Autor` = VALUES(`Autor`), `Bestelllink` = VALUES(`Bestelllink`), `NurPruefung` = VALUES(`NurPruefung`);\n\n')
        f.write("SELECT `Magazin`, COUNT(*) AS Artikel FROM `Magazin_Artikel` GROUP BY `Magazin`;\n")

def main():
    p = argparse.ArgumentParser(description='Zeitschriftenindex für die Sammlungsdatenbank aufbereiten')
    p.add_argument('--html', help='gespeicherter Heftindex der Retro Gamer (HTML)')
    p.add_argument('--xls', help='RETURN_ARCHIV.xls')
    p.add_argument('--ausgabe', default='var/magazin_import.sql')
    p.add_argument('--xlrd-pfad', help='Ordner mit dem Paket xlrd, falls nicht installiert')
    a = p.parse_args()
    if not a.html and not a.xls:
        p.error('mindestens --html oder --xls angeben')
    artikel = []
    if a.html:
        artikel += lese_retrogamer(a.html)
    if a.xls:
        artikel += lese_return(a.xls, a.xlrd_pfad)
    schreibe_sql(artikel, a.ausgabe)
    z = collections.Counter((x['Magazin'], x['Typ']) for x in artikel)
    print('%d Artikel -> %s' % (len(artikel), a.ausgabe))
    for k in sorted(z):
        print('  %-10s %-10s %5d' % (k[0], k[1], z[k]))
    print('  nur Prüfliste: %d' % sum(x['NurPruefung'] for x in artikel))
    ru = collections.Counter(x['Rubrik'] for x in artikel if x['Typ'] == 'offen' and x['Magazin'] == 'retrogamer')
    print('  Rubriken mit Typ "offen" (Retro Gamer): %d verschiedene, %d Artikel' % (len(ru), sum(ru.values())))

if __name__ == '__main__':
    main()
