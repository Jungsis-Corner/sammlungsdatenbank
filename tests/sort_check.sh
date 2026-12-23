#!/bin/bash
# Reihenfolge: „Nächster“ in Detail und Bearbeiten und die Zeilen des Exports müssen der Liste folgen, für jede Sortierung
# und Richtung. Ebenso „Nächster“ im Einkauf für verschiedene Filter. Nur lesend, nur lokal gegen die Testkopie.
#
#   tests/sort_check.sh [Basis-URL]
# Umgebung: ADMIN_USER, ADMIN_PASS, PARALLEL (Zahl gleichzeitiger Prüfungen, Standard 4).
export B=${1:-http://127.0.0.1:8124/sammlung}
export T; T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
export J="$T/jar"
curl -s -c "$J" -b "$J" -o /dev/null "$B/login.php"
curl -s -c "$J" -b "$J" -o /dev/null --data-urlencode "username=${ADMIN_USER:-admin}" --data-urlencode "password=${ADMIN_PASS:-geheim}" "$B/login.php"

sammlung() {   # sammlung <Seite> <Parameter der Liste>
  local ids vor='' id n v e fehler=''
  curl -s -b "$J" "$B/index.php?$2&page=$1" > "$T/l$$"
  ids=$(grep -o 'view\.php?id=[0-9]*' "$T/l$$" | sed 's/.*=//' | uniq | head -5)
  [ "$(echo "$ids" | wc -l)" -ge 5 ] || { echo "FEHLER  $2 Seite $1: zu wenige Einträge in der Liste"; return; }
  for id in $ids; do
    if [ -n "$vor" ]; then
      v=$(curl -s -b "$J" "$B/view.php?id=$vor&$2" | grep -o 'data-next="[^"]*"' | grep -o '[?;]id=[0-9]*' | sed 's/.*=//')
      e=$(curl -s -b "$J" "$B/edit.php?id=$vor&$2" | grep -o 'name="next_id" value="[0-9]*"' | grep -o '[0-9]*')
      [ "$v" = "$id" ] || fehler="$fehler Detail($vor→$v statt $id)"
      [ "$e" = "$id" ] || fehler="$fehler Bearbeiten($vor→$e statt $id)"
    fi
    vor=$id
  done
  echo "${fehler:+FEHLER }${fehler:-OK}  $2 Seite $1"
}
export_reihe() {   # erste 25 Titel: Export = Liste
  curl -s -b "$J" "$B/export.php?download=1&$1" > "$T/x$$"
  curl -s -b "$J" "$B/index.php?$1" > "$T/l$$"
  python3 -I - "$T/x$$" "$T/l$$" "$1" <<'P'
import csv,html,re,sys
z=list(csv.reader(open(sys.argv[1],encoding='utf-8-sig',newline=''),delimiter=';'))
exp=[' '.join(r[0].split()) for r in z[1:26]]
s=open(sys.argv[2],encoding='utf-8').read()
li=[' '.join(html.unescape(re.sub('<[^>]*>','',m)).split()) for m in re.findall(r'<a class="titel-link"[^>]*>(.*?)</a>',s,re.S)][:25]
print(('OK' if li and exp==li else 'FEHLER  Export-Reihenfolge')+'  Export '+sys.argv[3])
P
}
einkauf() {   # einkauf <Parameter der Einkaufsliste>
  local ids vor='' id n back fehler=''
  back=$(python3 -I -c 'import sys,urllib.parse;print(urllib.parse.quote("einkauf.php?"+sys.argv[1],safe=""))' "$1")
  ids=$(curl -s -b "$J" "$B/einkauf.php?$1" | grep -o 'id="e[0-9]*"' | grep -o '[0-9]*' | head -6)
  [ "$(echo "$ids" | wc -w)" -ge 2 ] || { echo "FEHLER  Einkauf $1: zu wenige Einträge"; return; }
  for id in $ids; do
    if [ -n "$vor" ]; then
      n=$(curl -s -b "$J" "$B/einkauf_edit.php?id=$vor&back=$back" | grep -o '<a [^>]*title="Nächster Eintrag"' | grep -o 'id=[0-9]*' | head -1 | sed 's/.*=//')
      [ "$n" = "$id" ] || fehler="$fehler Nächster($vor→$n statt $id)"
    fi
    vor=$id
  done
  echo "${fehler:+FEHLER }${fehler:-OK}  Einkauf $1"
}
export -f sammlung export_reihe einkauf

{
  for s in Bezeichnung Kategorie Jahr '%60Original%2FHomebrew%60' Material Zustand Verpackung Standort Box Einkaufsdatum Wert \
           'Link+zu+YouTube' 'Getestet+am' 'Getestet+Status'; do
    for d in asc desc; do
      echo "sammlung 1 'sort=$s&dir=$d'"; echo "sammlung 90 'sort=$s&dir=$d'"; echo "export_reihe 'sort=$s&dir=$d'"
    done
  done
  echo "sammlung 2 'sort=Wert&dir=desc&filter=spiel&oh=Original'"
  for p in '' 'status=geliefert' 'status=offen' 'kickstarter=ja' 'kickstarter=nein&page=2' 'db_status=erfasst' 'db_status=offen' \
           'sort=Kickstarter_Lieferdatum&dir=desc&kickstarter=ja' 'sort=Preis&dir=desc' 'sort=Kickstarter&dir=asc' 'q=a&sort=Bezeichnung&dir=asc'; do
    echo "einkauf '$p'"
  done
} | xargs -P "${PARALLEL:-4}" -d '\n' -I{} bash -c '{}' > "$T/erg"

grep FEHLER "$T/erg" | sort
n=$(wc -l < "$T/erg"); f=$(grep -c FEHLER "$T/erg")
echo "Geprüft: $n Reihenfolgen, Fehler: $f"
[ "$f" = 0 ] && [ "$n" -gt 0 ]
