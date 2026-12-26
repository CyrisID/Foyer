#!/bin/bash
# Das Paketupdate über HTTP, so wie es benutzt wird.
#
# WICHTIG: läuft gegen eine KOPIE der Installation. Ein Test, der ein Paket in
# den eigenen Programmordner einspielt, überschreibt die Dateien, die er gerade
# prüft.
#
# Aufruf: bash tests/paketupdate_web_test.sh
set -u
QUELLE="$(cd "$(dirname "$0")/.." && pwd)"
KOPIE=/tmp/foyer-webupdate
PAKET=/tmp/foyer-webpaket.zip
BASE=http://127.0.0.1:8310
JAR=/tmp/jar-webupdate.txt

ok=0; fehler=0
p() { if [ "$2" = "$3" ]; then printf '  %-52s ok\n' "$1"; ok=$((ok+1));
      else printf '  %-52s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; fehler=$((fehler+1)); fi }

rm -rf "$KOPIE" /tmp/foyer-webbau; rm -f "$PAKET" "$JAR"
cp -a "$QUELLE" "$KOPIE"
rm -rf "$KOPIE/var/backup"; mkdir -p "$KOPIE/var/backup"

# Ein Paket aus demselben Stand, mit einer Marke, an der sich der Tausch zeigt.
mkdir -p /tmp/foyer-webbau
cp -a "$QUELLE" /tmp/foyer-webbau/foyer
rm -f /tmp/foyer-webbau/foyer/config/config.php /tmp/foyer-webbau/foyer/var/installed.lock
rm -rf /tmp/foyer-webbau/foyer/var/backup /tmp/foyer-webbau/foyer/var/log/*
# ffprobe.exe gehört dem Betreiber und liegt nie im Paket. Sie ist 54 MB gross;
# mit ihr rissen wir post_max_size und PHP lieferte eine leere Anfrage.
rm -f /tmp/foyer-webbau/foyer/tools/ffprobe.exe
echo "aus dem Paket" > /tmp/foyer-webbau/foyer/templates/marke.twig
(cd /tmp/foyer-webbau && zip -qr "$PAKET" foyer)

cd "$KOPIE"
echo "// UNVERWECHSELBAR" >> config/config.php
cat > router.php <<'R'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($p !== '/' && is_file(__DIR__ . '/public' . $p)) { return false; }
require __DIR__ . '/public/index.php';
R
# Die Vorgaben von PHP fuer Uploads sind niedriger als das, was ein
# Foyer-Paket wiegt: upload_max_filesize steht ab Werk bei 2 MB, das Paket
# liegt hier mit Tests und Bildern darueber. Der Test gibt die Grenze selbst
# mit, sonst scheitert er an einer Einstellung statt an einem Fehler.
php -d upload_max_filesize=64M -d post_max_size=64M \
    -S 127.0.0.1:8310 -t public router.php > /tmp/webupdate-server.log 2>&1 &
S=$!
trap 'kill $S 2>/dev/null; rm -rf "$KOPIE" /tmp/foyer-webbau "$PAKET"' EXIT
sleep 2

anmelden() {  # $1 Jar  $2 Benutzer
    rm -f "$1"
    curl -s -c "$1" -b "$1" "$BASE/login" > /dev/null
    local t; t=$(grep foyer_csrf "$1" | awk '{print $7}')
    curl -s -o /dev/null -c "$1" -b "$1" -X POST "$BASE/login" \
         -d "_token=$t&username=$2&password=einsehrlangespw"
    grep foyer_csrf "$1" | awk '{print $7}'
}

T=$(anmelden "$JAR" konrad)

p "Die Maske zum Einspielen steht da" "$(curl -s -c $JAR -b $JAR $BASE/system | grep -c 'name="paket"')" "1"
p "Sie nennt, was geschont wird" \
  "$(curl -s -c $JAR -b $JAR $BASE/system | grep -c '<strong>config/config.php</strong>')" "1"
p "Ohne Datei wird abgewiesen" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $T" $BASE/system/paket)" "422"
p "Ohne CSRF-Merkmal 403" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST $BASE/system/paket)" "403"

# Der Test legt seinen Antragsteller selbst an. Sich auf Benutzer zu verlassen,
# die ein anderer Test hinterlassen hat, geht schief: nach installer_test.sh
# steht nur noch der eine Verwalter in der Datenbank.
HASH=$(php -r 'echo password_hash("einsehrlangespw", PASSWORD_DEFAULT);')
mysql foyer -e "INSERT INTO app_user (username, display_name, role, password_hash)
                VALUES ('pruefling', 'Prüfling', 'requester', '$HASH')
                ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = 'requester';"
JJ=/tmp/jar-webbruno.txt
TJ=$(anmelden "$JJ" pruefling)
p "Ein Antragsteller darf nicht einspielen" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JJ -b $JJ -X POST -H "X-CSRF-Token: $TJ" $BASE/system/paket)" "403"

# Etwas, das kein Foyer-Paket ist.
echo hallo > /tmp/egal.txt; (cd /tmp && zip -q /tmp/fremd.zip egal.txt)
p "Ein fremdes ZIP wird abgewiesen" \
  "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $T" -F "paket=@/tmp/fremd.zip" \
     $BASE/system/paket | grep -c 'Foyer-Paket')" "1"

ANTWORT=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $T" -F "paket=@$PAKET" "$BASE/system/paket")
p "Das Paket wird eingespielt"   "$(echo "$ANTWORT" | grep -c '\"eingespielt\"')" "1"
# Kommt dieselbe Version noch einmal, ist meist beim Bauen etwas schiefgegangen.
# Ohne Hinweis fällt das niemandem auf: die Dateien werden ersetzt, der Bericht
# sieht normal aus, und nur die Zahl im Fuß bleibt stehen.
p "Gleiche Version wird angemerkt" \
  "$(echo "$ANTWORT" | grep -c 'dieselbe Version wie der laufende Stand')" "1"
p "Die Marke aus dem Paket ist da" "$([ -f templates/marke.twig ] && echo ja || echo nein)" "ja"
p "Die Konfiguration ist unverändert" "$(grep -c UNVERWECHSELBAR config/config.php)" "1"
p "Die Sperrdatei liegt noch"    "$([ -f var/installed.lock ] && echo ja || echo nein)" "ja"
p "Es gibt einen Rückweg"        "$(ls var/backup/*_programm-*.zip 2>/dev/null | wc -l)" "1"
p "Die Anwendung antwortet danach" "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR $BASE/bestand)" "200"
p "Der Schemanachzug läuft durch" \
  "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $T" $BASE/system/schema | grep -c '\"migriert\"')" "1"

# Der Bericht muss den Seitenwechsel überleben: er stand bisher nur im Browser
# und war nach dem Neuladen weg — genau dann, wenn man ihn braucht.
p "Der Bericht wird aufgehoben" \
  "$(mysql -N -e "SELECT COUNT(*) FROM foyer.config WHERE name='letzter_updatebericht' AND value LIKE '%Paketupdate%'")" "1"
# Die Bilanz stand einmal doppelt drin: der Updater meldet sie selbst, und der
# Controller haengte sie noch einmal an.
p "Die Bilanz steht genau einmal darin" \
  "$(mysql -N -e "SELECT value FROM foyer.config WHERE name='letzter_updatebericht'" \
     | grep -oE 'ersetzt, [0-9]+ neu' | wc -l)" "1"
p "Und der Schemaschritt steht auch darin" \
  "$(mysql -N -e "SELECT COUNT(*) FROM foyer.config WHERE name='letzter_updatebericht' AND value LIKE '%nachgezogen%'")" "1"
p "Die Systemseite zeigt ihn zum Kopieren" \
  "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'id="berichttext"')" "1"
# Die Tafel steht neben Kacheln, die die volle Breite nutzen; ohne diesen
# Zusatz bliebe sie bei 940px stehen und saehe daneben abgeschnitten aus.
p "Die Tafel nutzt die volle Breite" \
  "$([ "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'tafel tafel--breit')" -ge 1 ] && echo ja)" "ja"
p "Und der Bericht auch" \
  "$([ "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'class=\"field bericht\"')" -ge 1 ] && echo ja)" "ja"
p "Das Stylesheet kennt beide Regeln" \
  "$(curl -s "$BASE/assets/app.css" | grep -cE '\.tafel--breit|^\.bericht \{')" "2"
p "Die Maske nennt die Upload-Grenze" \
  "$(curl -s -c $JAR -b $JAR $BASE/system | grep -c 'upload_max_filesize')" "1"

mysql foyer -e "DELETE FROM app_user WHERE username = 'pruefling';"

rm -f /tmp/fremd.zip /tmp/egal.txt
echo
printf '%d bestanden, %d fehlgeschlagen\n' "$ok" "$fehler"
[ "$fehler" -eq 0 ]
