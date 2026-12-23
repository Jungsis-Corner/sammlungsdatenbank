#!/bin/bash
# Smoke-Test der Sammlungsdatenbank (T2). Nur gegen eine lokale Testkopie mit Test-config.php und Wegwerf-Datenbank
# (Anleitung: tests/README.md), nie gegen die Produktion mit echten Zugangsdaten.
#
#   tests/smoke.sh [Basis-URL]              voller Test (Standard http://127.0.0.1:8124/sammlung)
#   tests/smoke.sh --header <URL>           nur Header-Prüfung einer öffentlichen Seite (auch live: keine Anmeldung, nur HEAD)
#   tests/smoke.sh --geschuetzt <Basis-URL> nur die Prüfung, dass interne Dateien nicht ausgeliefert werden (braucht Apache, live möglich)
#
# Umgebung: ADMIN_USER (admin), ADMIN_PASS (geheim), TMPDIR für die Cookie-Dateien.
# Ausgabe: je Fehler eine Zeile "FEHLER …", am Ende die Summe; Exit-Code 1 bei Fehlern.
# Die Header- und Schutzprüfungen setzen Apache mit .htaccess voraus (der PHP-Entwicklungsserver ignoriert sie).

ADMIN_USER=${ADMIN_USER:-admin}
ADMIN_PASS=${ADMIN_PASS:-geheim}
TMP=${TMPDIR:-/tmp}/smoke.$$
mkdir -p "$TMP"
trap 'rm -rf "$TMP"' EXIT
fail=0; total=0

ok()  { total=$((total+1)); }
bad() { total=$((total+1)); fail=$((fail+1)); echo "  FEHLER $*"; }

# ---------- Header-Prüfung (nur Kopfzeilen) ----------
pruefe_header() {   # pruefe_header <URL>
  local h; h=$(curl -sI "$1" | tr -d '\r')
  [ -n "$h" ] || { bad "Header: keine Antwort von $1"; return; }
  local n
  for name in x-content-type-options x-frame-options referrer-policy permissions-policy strict-transport-security content-security-policy; do
    n=$(printf '%s\n' "$h" | grep -ci "^$name:")
    if [ "$n" = "1" ]; then ok; else bad "Header $name kommt ${n}-mal vor (erwartet: 1)"; fi
  done
  local csp; csp=$(printf '%s\n' "$h" | grep -i "^content-security-policy:" | head -1)
  case "$csp" in *unsafe-inline*|*unsafe-eval*) bad "CSP enthält unsafe-inline/unsafe-eval";; *) ok;; esac
  case "$csp" in *"script-src 'self'"*) ok;; *) bad "CSP: script-src 'self' fehlt";; esac
  printf '%s\n' "$h" | grep -qi "^content-security-policy-report-only:" && bad "CSP-Report-Only steht noch im Header" || ok
  printf '%s\n' "$h" | grep -qi "^strict-transport-security: max-age=[0-9]" && ok || bad "HSTS ohne max-age"
}

# ---------- Interne Dateien dürfen nicht ausgeliefert werden ----------
pruefe_geschuetzt() {   # pruefe_geschuetzt <Basis-URL>
  local p code
  for p in schema.sql config.php config.example.php CLAUDE.md migrations/README.md migrations/2026-10-13_06_geld.sql \
           cache/ .htaccess .gitignore php-error.log maintenance.flag var/ docs/uebergabe.md tools/magazin_import.py \
           wp-config.php debug_session.php token_test.php logtest.php mini-finder.php phpinfo.php readme.txt RETURN_ARCHIV.xls; do
    code=$(curl -s -o /dev/null -w "%{http_code}" "$1/$p")
    case "$code" in 403|404) ok;; *) bad "$p liefert HTTP $code (erwartet 403/404)";; esac
  done
  code=$(curl -s -o /dev/null -w "%{http_code}" "$1/gibt-es-nicht-$$.php")
  [ "$code" = "404" ] && ok || bad "Unbekannte Seite liefert HTTP $code (erwartet 404)"
}

case "$1" in
  --header)    pruefe_header "${2:?URL fehlt}";    echo "Geprüft: $total, Fehler: $fail"; [ $fail = 0 ]; exit $?;;
  --geschuetzt) pruefe_geschuetzt "${2:?URL fehlt}"; echo "Geprüft: $total, Fehler: $fail"; [ $fail = 0 ]; exit $?;;
esac

B=${1:-http://127.0.0.1:8124/sammlung}
J="$TMP/jar"; G="$TMP/jar_gast"; O="$TMP/out.html"

# ---------- Anmeldung ----------
curl -s -c "$J" -b "$J" -o /dev/null "$B/login.php"
loc=$(curl -s -c "$J" -b "$J" -o /dev/null -w "%{redirect_url}" --data-urlencode "username=$ADMIN_USER" --data-urlencode "password=$ADMIN_PASS" "$B/login.php")
[ -n "$loc" ] && ok || { bad "Admin-Anmeldung schlägt fehl (kein Redirect)"; echo "Abbruch."; exit 1; }
curl -s -c "$G" -b "$G" -o /dev/null "$B/login.php"
loc=$(curl -s -c "$G" -b "$G" -o /dev/null -w "%{redirect_url}" --data-urlencode "username=gast" --data-urlencode "password=gast" "$B/login.php")
[ -n "$loc" ] && ok || bad "Gast-Anmeldung schlägt fehl"

# falsches Passwort darf nicht anmelden
loc=$(curl -s -o /dev/null -w "%{redirect_url}" --data-urlencode "username=$ADMIN_USER" --data-urlencode "password=falsch-$$" "$B/login.php")
[ -z "$loc" ] && ok || bad "Falsches Passwort wird weitergeleitet ($loc)"

# Redirect-Ziel darf nie extern sein
for ziel in '//evil.example' 'https://evil.example' '/\evil.example' 'javascript:alert(1)'; do
  loc=$(curl -s -o /dev/null -w "%{redirect_url}" --data-urlencode "username=gast" --data-urlencode "password=gast" --data-urlencode "to=$ziel" "$B/login.php")
  case "$loc" in *evil.example*|javascript:*) bad "Login-Weiterleitung to=$ziel landet bei $loc";; *) ok;; esac
done

# ---------- Seiten ----------
# Ermittelt zwei vorhandene IDs für Detail/Bearbeiten (die erste und eine mittlere der Liste)
IDS=$(curl -s -b "$J" "$B/index.php" | grep -o 'view.php?id=[0-9]*' | head -2 | sed 's/.*=//')
ID1=$(echo "$IDS" | sed -n 1p); ID2=$(echo "$IDS" | sed -n 2p)
[ -n "$ID1" ] && ok || { bad "Keine Einträge in der Liste gefunden"; ID1=1; ID2=2; }

# check <Jar> <Beschriftung> <URL> [erwarteter Status, Standard 200]
check() {
  local jar=$1 label=$2 url=$3 want=${4:-200} code
  code=$(curl -s -c "$jar" -b "$jar" -o "$O" -w "%{http_code}" "$url")
  if [ "$code" != "$want" ]; then bad "$label: HTTP $code (erwartet $want)"; return; fi
  ok
  [ "$want" = "200" ] || return
  # PHP-Meldungen im HTML
  if grep -qE "(Warning|Notice|Deprecated|Fatal error|Uncaught|Stack trace)[: ]" "$O"; then bad "$label: PHP-Meldung im HTML"; fi
  # CSP (S9): kein Inline-CSS/-JS, keine Inline-Handler
  if grep -qiE "<style[ >]" "$O"; then bad "$label: Inline-<style>"; fi
  if grep -qiE "<script([^>]*)>" "$O" && grep -iE "<script([^>]*)>" "$O" | grep -viq "src="; then
    # Skripte ohne src: nur tolerieren, wenn type kein JavaScript ist (z. B. JSON)
    if grep -iE "<script([^>]*)>" "$O" | grep -vi "src=" | grep -viq 'type="application/\(ld+\)\?json"'; then bad "$label: Inline-<script>"; fi
  fi
  if grep -qiE '<[a-z][^>]*[ "]style="' "$O"; then bad "$label: style=-Attribut"; fi
  if grep -qiE '<[a-z][^>]* on(click|change|submit|input|load|keyup|keydown|focus|blur|error)=' "$O"; then bad "$label: Inline-Handler (onclick …)"; fi
  # Seitengerüst (Barrierefreiheit, Phase 6): Titel, Sprunglink, main
  if [ "$3" != "$B/manifest.php" ] && grep -qi "<html" "$O"; then
    tr '\n' ' ' < "$O" | grep -qi '<title>[^<]*[^< ][^<]*</title>' || bad "$label: <title> fehlt oder leer"
    grep -qi 'id="inhalt"' "$O" || bad "$label: id=\"inhalt\" fehlt"
  fi
}

ADMIN_SEITEN=(
  "index.php" "index.php?page=2" "index.php?sort=Jahr&dir=desc" "index.php?pp=50" "index.php?q=a"
  "view.php?id=$ID1" "view.php?id=$ID2" "edit.php?id=$ID1" "edit.php"
  "einkauf.php" "einkauf_edit.php" "zeitschriften.php" "magazin_pruefung.php" "statistik.php" "export.php" "einstellungen.php" "bildpruefung.php"
  "manage_kategorie.php" "manage_hersteller.php" "manage_publisher.php" "manage_material.php" "manage_standort.php"
  "manage_box.php" "manage_verkaeufer.php" "manage_zustand.php" "manage_verpackung.php" "manage_datentraeger.php"
  "logview.php" "offline.php" "manifest.php"
)
for p in "${ADMIN_SEITEN[@]}"; do check "$J" "Admin $p" "$B/$p"; done

check "$J" "404.php" "$B/404.php" 404
check "$TMP/jar_leer" "Anmeldeseite" "$B/login.php"

# Seiten, die nur Admins sehen: Gast bekommt 403
for p in einstellungen.php bildpruefung.php zeitschriften.php magazin_pruefung.php manage_hersteller.php manage_kategorie.php einkauf_edit.php logview.php; do
  check "$G" "Gast $p" "$B/$p" 403
done
# Gast sieht Liste, Detail, Statistik
for p in "index.php" "view.php?id=$ID1" "statistik.php"; do check "$G" "Gast $p" "$B/$p"; done
# Gast: Export aus
code=$(curl -s -b "$G" -o /dev/null -w "%{http_code}" "$B/export.php?download=1")
case "$code" in 403|404|302) ok;; *) bad "Gast-Export liefert HTTP $code";; esac

# Ohne Anmeldung: Umleitung zur Anmeldung, nie Inhalt
for p in index.php "view.php?id=$ID1" edit.php einkauf.php statistik.php export.php einstellungen.php; do
  r=$(curl -s -o /dev/null -w "%{http_code} %{redirect_url}" "$B/$p")
  case "$r" in "302 "*login.php*) ok;; *) bad "Ohne Anmeldung $p: $r (erwartet Umleitung auf login.php)";; esac
done

# ---------- POST ohne CSRF-Token ----------
for ep in delete.php einkauf_delete.php edit.php; do
  for tok in "" "csrf=" "csrf=falsch"; do
    code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -d "id=$ID1" ${tok:+-d "$tok"} "$B/$ep")
    case "$code" in 400|403|405|302) ok;; *) bad "POST $ep ohne gültiges Token (${tok:-kein Token}): HTTP $code";; esac
  done
  # GET darf nichts ändern
  code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" "$B/$ep?id=$ID1&delete=1")
  case "$code" in 200|302|400|403|404|405) ok;; *) bad "GET $ep: HTTP $code";; esac
done
# der Eintrag muss noch da sein
check "$J" "Eintrag $ID1 nach POST-Versuchen" "$B/view.php?id=$ID1"

# ---------- Bild-Upload und Medienliste (B5/B6) ----------
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" "$B/bild_upload.php");                       [ "$code" = "405" ] && ok || bad "bild_upload.php per GET: HTTP $code (erwartet 405)"
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -F "csrf=" -F "bild=@/dev/null" "$B/bild_upload.php"); [ "$code" = "400" ] && ok || bad "bild_upload.php ohne Token: HTTP $code (erwartet 400)"
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -F "csrf=falsch" "$B/bild_upload.php");     [ "$code" = "400" ] && ok || bad "bild_upload.php mit falschem Token: HTTP $code (erwartet 400)"
code=$(curl -s -b "$G" -o /dev/null -w "%{http_code}" -F "csrf=falsch" "$B/bild_upload.php");     [ "$code" = "403" ] && ok || bad "bild_upload.php als Gast: HTTP $code (erwartet 403)"
code=$(curl -s -o /dev/null -w "%{http_code}" -F "csrf=x" "$B/bild_upload.php");                  [ "$code" = "403" ] && ok || bad "bild_upload.php ohne Anmeldung: HTTP $code (erwartet 403)"
code=$(curl -s -b "$G" -o /dev/null -w "%{http_code}" "$B/api_medien.php");                       [ "$code" = "403" ] && ok || bad "api_medien.php als Gast: HTTP $code (erwartet 403)"
code=$(curl -s -o /dev/null -w "%{http_code}" "$B/api_medien.php");                               [ "$code" = "403" ] && ok || bad "api_medien.php ohne Anmeldung: HTTP $code (erwartet 403)"
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" "$B/api_medien.php");                       case "$code" in 200|404) ok;; *) bad "api_medien.php als Admin: HTTP $code";; esac

# ---------- Zeitschriftenindex (nur Admin): Suche, Filter, Prüfseite, POST nur mit Token ----------
for p in "zeitschriften.php?q=mario" "zeitschriften.php?magazin=return&typ=spiel&treffer=ja&sort=titel&dir=asc" "zeitschriften.php?page=2" "magazin_pruefung.php?status=automatisch" "magazin_pruefung.php?status=vorschlag&magazin=return&q=a"; do
  check "$J" "Zeitschriften $p" "$B/$p"
done
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -d "action=abgleich" "$B/magazin_pruefung.php");              [ "$code" = "400" ] && ok || bad "magazin_pruefung.php POST ohne Token: HTTP $code (erwartet 400)"
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -d "action=abgleich" -d "csrf=falsch" "$B/magazin_pruefung.php"); [ "$code" = "400" ] && ok || bad "magazin_pruefung.php POST mit falschem Token: HTTP $code (erwartet 400)"
code=$(curl -s -b "$G" -o /dev/null -w "%{http_code}" -d "action=abgleich" "$B/magazin_pruefung.php");              [ "$code" = "403" ] && ok || bad "magazin_pruefung.php POST als Gast: HTTP $code (erwartet 403)"
curl -s -b "$J" --get --data-urlencode 'q="><script>x</script>' "$B/zeitschriften.php" | grep -q '<script>x</script>' && bad "zeitschriften.php: Suchtext unmaskiert ausgegeben" || ok
curl -s -b "$G" "$B/view.php?id=$ID1" | grep -q 'In Zeitschriften' && bad "view.php zeigt Gästen „In Zeitschriften“" || ok

# ---------- Einkauf: Vor/Zurück mit Status-Filter der Einkaufsliste ----------
EK=$(curl -s -b "$J" "$B/einkauf.php" | grep -o 'einkauf_edit.php?id=[1-9][0-9]*' | head -1 | sed 's/.*=//')
for s in offen geliefert; do
  check "$J" "Einkauf bearbeiten, status=$s" "$B/einkauf_edit.php?id=${EK:-0}&back=einkauf.php%3Fstatus%3D$s"
done

# ---------- Bezeichnung ist Pflicht: Formular mit Meldung und Eingaben, nichts gespeichert ----------
TOK=$(curl -s -b "$J" "$B/edit.php" | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
for a in save dup; do
  code=$(curl -s -b "$J" -o "$O" -w "%{http_code}" --data-urlencode "csrf=$TOK" -d "action=$a" --data-urlencode "Bezeichnung=  " --data-urlencode "Seriennummer=SMOKE-$$" "$B/edit.php?id=0")
  { [ "$code" = "200" ] && grep -q 'Bitte eine Bezeichnung eingeben' "$O" && grep -q "SMOKE-$$" "$O"; } && ok || bad "edit.php ($a) ohne Bezeichnung: HTTP $code oder Meldung/Eingaben fehlen"
done

# ---------- Ungültige Eingaben: nichts gespeichert, Meldung je Feld, Eingaben bleiben ----------
O_KOPF="Origin: $(echo "$B" | grep -o '^https\?://[^/]*')"
curl -s -b "$J" -o "$O" --data-urlencode "csrf=$TOK" -d action=save -d "Bezeichnung=SMOKE-$$" -d "Hersteller_text=Gibtsnicht-$$" -d "Wert=zwoelf" -d "Jahr=99999" -d "Einkaufsdatum=99.99.2020" "$B/edit.php?id=0"
for t in "„Gibtsnicht-$$“ gibt es nicht" "kein gültiger Betrag" "ist kein Jahr" "kein gültiges Datum" 'value="zwoelf"' 'value="99.99.2020"'; do
  grep -q "$t" "$O" && ok || bad "edit.php ungültige Eingaben: „$t“ fehlt"
done
curl -s -b "$J" "$B/index.php?q=SMOKE-$$" | grep -q "Keine Treffer" && ok || bad "edit.php hat trotz ungültiger Eingaben gespeichert"
curl -s -b "$J" -o "$O" --data-urlencode "csrf=$TOK" -d "id=0" -d "Bezeichnung=SMOKE-$$" -d "Preis=abc" -d "Notizen=Notiz-$$" "$B/einkauf_edit.php"
{ grep -q "kein gültiger Betrag" "$O" && grep -q "Notiz-$$" "$O"; } && ok || bad "einkauf_edit.php: Meldung oder Eingaben fehlen"

# ---------- Untere Leiste (Handy): genau einmal je Seite, mit nav.js; Gäste ohne Einkäufe und Hinzufügen ----------
for p in index.php einkauf.php statistik.php zeitschriften.php einstellungen.php export.php manage_material.php manage_kategorie.php bildpruefung.php magazin_pruefung.php; do
  curl -s -b "$J" -o "$O" "$B/$p"
  { [ "$(grep -o 'class="bottomnav"' "$O" | wc -l)" = 1 ] && grep -q 'assets/nav.js?v=' "$O" && grep -q 'href="einkauf.php"' "$O"; } && ok || bad "$p: untere Leiste, nav.js oder „Einkäufe“ fehlt"
done
for p in index.php statistik.php; do
  curl -s -b "$G" -o "$O" "$B/$p"
  { grep -q 'class="bottomnav"' "$O" && ! grep -q 'href="einkauf.php"\|<span>Hinzufügen</span>' "$O"; } && ok || bad "Gast $p: untere Leiste fehlt oder zeigt Admin-Punkte"
done

# ---------- Museumseinstieg: neue Sitzungs-ID, noindex, danach Museumsansicht ----------
M="$TMP/jar_museum"; rm -f "$M"
curl -s -c "$M" -b "$M" -o /dev/null "$B/login.php"; alt=$(awk '/PHPSESSID/{print $7}' "$M")
curl -s -c "$M" -b "$M" -D "$O" -o /dev/null "$B/museum/start.php"; neu=$(awk '/PHPSESSID/{print $7}' "$M")
{ [ -n "$neu" ] && [ "$alt" != "$neu" ]; } && ok || bad "museum/start.php vergibt keine neue Sitzungs-ID"
grep -qi '^x-robots-tag: noindex' "$O" && ok || bad "museum/start.php ohne noindex"
curl -s -b "$M" "$B/index.php?museum=1" | grep -q 'Museum beenden' && ok || bad "Museumsansicht nach museum/start.php fehlt"
curl -s -b "$J" -o /dev/null -w "%{redirect_url}" "$B/museum/start.php" | grep -q 'museum=1' && bad "Admin wird in den Museum-Modus geschickt" || ok

# ---------- Barcode-Bibliothek liegt lokal, keine fremden Skripte ----------
[ "$(curl -s -o /dev/null -w "%{http_code}" "$B/assets/zxing-0.19.2.min.js?v=1")" = 200 ] && ok || bad "assets/zxing-0.19.2.min.js fehlt"
curl -s "$B/assets/edit.js" | grep -q "s.src *= *'https\?:" && bad "edit.js lädt ein fremdes Skript" || ok

# ---------- Export: Listenspalten und vollständiger Export (nur Admin) ----------
curl -s -b "$J" "$B/export.php?download=1&hersteller=1" | head -1 | grep -q 'Bezeichnung;Kategorie;Jahr;Original/Homebrew;Material;Zustand;Verpackung;Standort;Box;Einkaufsdatum;"Getestet am";"Getestet Status";Wert' && ok || bad "export.php: Spalten der Liste haben sich geändert"
curl -s -b "$J" "$B/export.php?download=1&umfang=alles&q=a" > "$O"
head -1 "$O" | grep -q 'ID;Bezeichnung;.*Hersteller;Publisher;.*Barcode;.*Einkaufspreis;.*Beschreibung' && ok || bad "vollständiger Export: Spalten fehlen"
[ "$(wc -l < "$O")" = "$(curl -s -b "$J" "$B/export.php?download=1&q=a" | wc -l)" ] && ok || bad "vollständiger Export: andere Zeilenzahl als der Export der Liste"
curl -s -b "$G" "$B/export.php?download=1&umfang=alles" | grep -q 'Einkaufspreis' && bad "Gast bekommt den vollständigen Export" || ok

# ---------- Unbekannte IDs ----------
check "$J" "edit.php unbekannte ID" "$B/edit.php?id=99999999" 404
check "$J" "einkauf_edit.php unbekannte ID" "$B/einkauf_edit.php?id=99999999" 404
curl -s -L -b "$J" -c "$J" -o "$O" --data-urlencode "csrf=$TOK" -d "id=99999999" "$B/delete.php"; grep -q "Nichts gelöscht" "$O" && ok || bad "delete.php meldet Erfolg für eine unbekannte ID"

# ---------- Altes Token und abgelaufene Anmeldung: Eingaben bleiben erhalten, nichts gespeichert ----------
curl -s -b "$J" -o "$O" -H "$O_KOPF" -d csrf=alt -d "Bezeichnung=SMOKE-$$" "$B/edit.php?id=0"
{ grep -q "Nicht gespeichert" "$O" && grep -q "SMOKE-$$" "$O"; } && ok || bad "edit.php mit altem Token: Meldung oder Eingaben fehlen"
code=$(curl -s -b "$J" -o /dev/null -w "%{http_code}" -H "Origin: https://evil.example" -d csrf=alt -d "Bezeichnung=x" "$B/edit.php?id=0"); [ "$code" = 400 ] && ok || bad "edit.php mit altem Token von fremder Seite: HTTP $code (erwartet 400)"
for ziel in "edit.php?id=$ID1" "einkauf_edit.php?id=${EK:-0}"; do
  A="$TMP/jar_ab"; rm -f "$A"
  curl -s -c "$A" -b "$A" -o /dev/null -H "$O_KOPF" -d csrf=alt -d "id=${ziel##*=}" -d "Bezeichnung=ENTWURF-$$" "$B/$ziel"
  curl -s -c "$A" -b "$A" "$B/login.php" | grep -q "Eingaben sind noch da" && ok || bad "$ziel: Anmeldeseite ohne Hinweis auf die Eingaben"
  curl -s -L -c "$A" -b "$A" -o "$O" --data-urlencode "username=$ADMIN_USER" --data-urlencode "password=$ADMIN_PASS" --data-urlencode "to=/sammlung/$ziel" "$B/login.php"
  { grep -q "ENTWURF-$$" "$O" && grep -q "Noch nicht gespeichert" "$O"; } && ok || bad "$ziel: Eingaben nach der Anmeldung verloren"
  curl -s -b "$A" "$B/$ziel" | grep -q "ENTWURF-$$" && bad "$ziel: Entwurf wurde gespeichert oder erscheint zweimal" || ok
done

# ---------- Übernahme aus dem Einkauf (hakt ihn ab) und Dublettenwarnung; die Testeinträge werden wieder gelöscht ----------
neu() { curl -s -b "$J" -c "$J" -o "$O" -w "%{redirect_url}" --data-urlencode "csrf=$TOK" -d "Bezeichnung=SMOKEDUB-$$" "$@" "$B/edit.php?id=0" | grep -o 'id=[0-9]*' | cut -d= -f2; }
db_an() { curl -s -b "$J" "$B/einkauf_edit.php?id=$EK" | grep -A1 'id="f_DB_Eintrag_erstellt"' | grep -q checked; }
db_setzen() { curl -s -b "$J" -c "$J" -o /dev/null --data-urlencode "csrf=$TOK" -d action=toggle -d "toggle=DB_Eintrag_erstellt:$1:$EK" "$B/einkauf.php"; }
if [ -n "$EK" ]; then
  db_an && VORHER=1 || VORHER=0
  db_setzen 0
  curl -s -b "$J" "$B/edit.php?id=0&einkauf_id=$EK" | grep -q "name=\"einkauf_id\" value=\"$EK\"" && ok || bad "edit.php führt die Einkaufs-ID nicht mit"
  N1=$(neu -d "einkauf_id=$EK"); [ -n "$N1" ] && ok || bad "neuer Eintrag aus dem Einkauf wurde nicht angelegt"
  db_an && ok || bad "Einkauf nach der Übernahme nicht abgehakt"
  db_setzen 0
  N2=$(neu -d "einkauf_id=$EK")
  { [ -z "$N2" ] && grep -q "Trotzdem speichern" "$O" && grep -q "view.php?id=$N1\"" "$O" && grep -q "name=\"einkauf_id\" value=\"$EK\"" "$O"; } && ok || bad "Dublettenwarnung fehlt oder unvollständig"
  db_an && bad "Einkauf abgehakt, obwohl nur gewarnt wurde" || ok
  N3=$(neu -d dubletten_ok=1); [ -n "$N3" ] && ok || bad "„Trotzdem speichern“ legt keinen Eintrag an"
  for n in $N1 $N2 $N3; do curl -s -b "$J" -c "$J" -o /dev/null --data-urlencode "csrf=$TOK" -d "id=$n" "$B/delete.php"; done
  db_setzen "$VORHER"
  curl -s -b "$J" "$B/index.php?q=SMOKEDUB-$$" | grep -q 'view.php?id=' && bad "Testeinträge SMOKEDUB nicht gelöscht" || ok
fi

# ---------- Gast: Filter und Sortierung nach ausgeblendeten Feldern wirken nicht ----------
gast_liste() { curl -s -b "$G" "$B/index.php$1" | grep -o 'view.php?id=[0-9]*' | tr '\n' ' '; }
alle=$(gast_liste "")
[ -n "$alle" ] && ok || bad "Gast-Liste ist leer"
for p in "?standort=1" "?box=1" "?sort=Wert&dir=desc" "?sort=Standort&dir=desc" "?sort=Box&dir=desc"; do
  [ "$(gast_liste "$p")" = "$alle" ] && ok || bad "Gast index.php$p ändert die Liste"
done
curl -s -b "$G" "$B/index.php?standort=1" | grep -q 'Standort: ' && bad "Gast sieht den Namen des Standorts" || ok

# ---------- Listen statt einfacher Werte in der Adresse (?q[]=x): kein Fehler 500 ----------
for p in index.php view.php export.php einkauf.php zeitschriften.php manage_material.php manage_kategorie.php edit.php; do
  for k in q sort filter material box; do
    code=$(curl -g -s -b "$J" -o /dev/null -w "%{http_code}" "$B/$p?$k[]=x&id=$ID1")
    [ "$code" = 200 ] && ok || bad "$p?$k[]=x: HTTP $code (erwartet 200)"
  done
done
code=$(curl -g -s -o /dev/null -w "%{http_code}" "$B/login.php?to[]=x"); [ "$code" = 200 ] && ok || bad "login.php?to[]=x: HTTP $code (erwartet 200)"

# ---------- Filter-Seiten (Auszug, die vollständige Prüfung steht in tests/filter_check.sh) ----------
for p in "index.php?filter=spiel" "index.php?verkauf=1" "index.php?standort=1" "index.php?box=1" "index.php?material=1"; do
  check "$J" "Filter $p" "$B/$p"
done

echo "Geprüft: $total, Fehler: $fail"
[ $fail = 0 ]
