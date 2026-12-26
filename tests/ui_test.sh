#!/bin/bash
# Führt die Oberfläche über HTTP durch: Anmeldung, alle Seiten, Rollenrechte,
# Anträge. Startet dafür den eingebauten PHP-Server, weil IIS unter Linux
# nicht zur Verfügung steht; unter Windows leistet die web.config dasselbe.
#
# Vorbedingung: eingerichtete Installation mit Bestand und einem Konto
# "konrad" mit dem Kennwort aus der Variable PASSWORT.
#
# Aufruf:  bash tests/ui_test.sh

set -u
cd "$(dirname "$0")/.."

BASE=http://127.0.0.1:8080
rm -f /tmp/jar-*.txt

cat > router.php <<'EOF'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . '/public' . $path)) { return false; }
// Dieselbe Inhaltsrichtlinie wie unter IIS. Der eingebaute Server liest die
// web.config nicht, und so fiel nie auf, dass Alpine dort stumm blieb.
if (preg_match('/name="Content-Security-Policy" value="([^"]+)"/',
        (string) file_get_contents(__DIR__ . '/public/web.config'), $csp)) {
    header('Content-Security-Policy: ' . $csp[1]);
}
require __DIR__ . '/public/index.php';
EOF

php -S 127.0.0.1:8080 -t public router.php > /tmp/php-server.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
sleep 2

pass=0; fail=0
check() {
    if [ "$2" = "$3" ]; then printf '  %-52s ok\n' "$1"; pass=$((pass+1));
    else printf '  %-52s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; fail=$((fail+1)); fi
}
code() { curl -s -o /dev/null -w '%{http_code}' -c "$1" -b "$1" "$BASE$2"; }
body() { curl -s -c "$1" -b "$1" "$BASE$2"; }
# Die Skripte stehen in public/assets/js. Prüfungen auf ihren Inhalt lesen
# die Seite oder Vorlage deshalb samt der Skripte, die sie einbindet.
mitskripten() {  # $1 = HTML einer Seite
    printf '%s\n' "$1"
    for js in $(printf '%s' "$1" | grep -oE '/assets/js/[a-z0-9-]+\.js' | sort -u); do curl -s "$BASE$js"; done
}
vorlage() {  # $1 = Pfad der Vorlage
    cat "$1"
    for js in $(grep -oE '/assets/js/[a-z0-9-]+\.js' "$1" | sort -u); do cat "public$js"; done
}

# Ein laufender Download - nur fuer die Pruefungen, die einen brauchen.
#
# Er gehoert NICHT in die gemeinsame Ausgangslage: Import und Wartung setzen
# eine leere Warteschlange voraus, und ein Auftrag darin laesst dort ein
# Dutzend Pruefungen umkippen. Deshalb wird er hier angelegt und gleich wieder
# weggeraeumt.
auftrag_anlegen() {
    mysql foyer -e "
        INSERT INTO download_client (name, implementation, enabled, settings)
        SELECT 'Testclient', 'nzbget', 1, '{\"host\":\"127.0.0.1\",\"port\":6789}'
         WHERE NOT EXISTS (SELECT 1 FROM download_client WHERE name = 'Testclient');
        INSERT INTO queue_item (item_id, download_client_id, download_id, title,
                                quality_id, size, size_left, status)
        SELECT (SELECT id FROM media_item ORDER BY id LIMIT 1),
               (SELECT id FROM download_client WHERE name = 'Testclient'),
               'ui-test', 'Test.Auftrag.2026.1080p', 3, 1000000000, 400000000, 'downloading';
        INSERT INTO queue_unit (queue_id, unit_id)
        SELECT LAST_INSERT_ID(), (
            -- Eine Folge OHNE Datei: nur die steht in «In Bearbeitung», und
            -- genau dort soll der Fortschritt auftauchen.
            SELECT u.id FROM media_unit u
              LEFT JOIN unit_file uf ON uf.unit_id = u.id
             WHERE uf.unit_id IS NULL AND u.monitored = 1
             ORDER BY u.id LIMIT 1);" 2>/dev/null
}

auftrag_weg() {
    mysql foyer -e "DELETE FROM queue_item WHERE download_id = 'ui-test';
                    DELETE FROM download_client WHERE name = 'Testclient';" 2>/dev/null
}

# Ausgangslage herstellen, damit der Lauf wiederholbar ist.
mysql -e "DELETE FROM foyer.app_log; DELETE FROM foyer.app_session; DELETE FROM foyer.request;
          DELETE FROM foyer.command;
          DELETE FROM foyer.indexer WHERE name IN ('Zweiter','Assistentenindexer');
          DELETE FROM foyer.app_user WHERE username='neuling';" 2>/dev/null

# Was frühere Läufe angelegt oder verändert haben, zurücknehmen. Sonst ist der
# Test nur beim ersten Mal aussagekräftig.
mysql -e "DELETE FROM foyer.media_item WHERE tmdb_id IN (777001, 888002);
          UPDATE foyer.media_item
             SET metadata_source = 'tmdb', metadata_id = CAST(tmdb_id AS CHAR)
           WHERE tmdb_id IS NOT NULL AND metadata_id IS NULL;" 2>/dev/null

# --- Weitere Benutzer anlegen ---------------------------------------------
php -r '
require "vendor/autoload.php";
use App\Core\Database;
$s = require "config/config.php";
$db = new Database($s["db"]);
foreach ([["anna","manager","Anna"],["bruno","requester","Bruno"]] as [$u,$r,$n]) {
    if ($db->scalar("SELECT id FROM app_user WHERE username = ?", [$u]) === null) {
        $db->insert("app_user", ["username"=>$u,"display_name"=>$n,"role"=>$r,
            "password_hash"=>password_hash(getenv("PASSWORT") ?: "einsehrlangespw", PASSWORD_DEFAULT)]);
    }
}
echo "Benutzer bereit\n";'

echo
echo "== 1  Ohne Anmeldung"
check "Startseite leitet zur Anmeldung"      "$(curl -s -o /dev/null -w '%{redirect_url}' $BASE/ | grep -c login)" "1"
check "Bestand leitet zur Anmeldung"          "$(curl -s -o /dev/null -w '%{redirect_url}' $BASE/bestand | grep -c login)" "1"
check "Schnittstelle antwortet mit 401"       "$(curl -s -o /dev/null -w '%{http_code}' $BASE/api/activity)" "401"
check "Anmeldeseite erreichbar"               "$(curl -s -o /dev/null -w '%{http_code}' $BASE/login)" "200"

echo
echo "== 2  Anmeldung"
JAR=/tmp/jar-admin.txt
curl -s -c $JAR -b $JAR "$BASE/login" > /dev/null
TOKEN=$(grep foyer_csrf $JAR | awk '{print $7}')
check "Falsches Kennwort wird abgewiesen" \
  "$(curl -s -c $JAR -b $JAR -X POST "$BASE/login" -d "_token=$TOKEN&username=konrad&password=falsch" | grep -c 'stimmt nicht')" "1"
check "Richtige Zugangsdaten leiten weiter" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST "$BASE/login" -d "_token=$TOKEN&username=konrad&password=${PASSWORT:-einsehrlangespw}")" "302"
check "Sitzung in der Datenbank"          "$(mysql -N -e 'SELECT COUNT(*) FROM foyer.app_session')" "1"
# Seit 0.8.20 steht dort der Prüfwert des Kekses, nicht der Keks selbst.
KEKS=$(grep foyer_session $JAR | awk '{print $7}')
check "Dort steht der Prüfwert, nicht der Keks" \
  "$(mysql -N -e 'SELECT token FROM foyer.app_session')" \
  "$(php -r 'echo base64_encode(hash("sha256", $argv[1], true));' "$KEKS")"
check "Seiten gehen komprimiert raus, wenn der Browser es kann" \
  "$(curl -s -D - -o /dev/null -H 'Accept-Encoding: gzip' -b $JAR $BASE/ | grep -ci '^content-encoding: gzip')" "1"
check "Und lassen sich entpacken" "$(curl -s --compressed -b $JAR $BASE/ | grep -c '</html>')" "1"
check "Ohne Angebot des Browsers unkomprimiert" \
  "$(curl -s -D - -o /dev/null -b $JAR $BASE/ | grep -ci '^content-encoding')" "0"

echo
echo "== 3  Alle Seiten als Administrator"
for path in / /bestand "/bestand?view=poster" /kalender /fehlt /warteschlange /verlauf /antraege /entdecken; do
    check "GET $path" "$(code $JAR "$path")" "200"
done
ITEM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' ORDER BY id LIMIT 1")
check "GET /eintrag/$ITEM"          "$(code $JAR "/eintrag/$ITEM")" "200"
check "GET /eintrag/999999 ist 404" "$(code $JAR "/eintrag/999999")" "404"
check "GET /gibtsnicht ist 404"     "$(code $JAR "/gibtsnicht")" "404"

echo
echo "== 4  Inhalte stimmen"
body $JAR "/bestand?view=list" > /tmp/lib.html
check "Filme & Serien zeigt Einträge"       "$(grep -c '<tr>' /tmp/lib.html)" "$(( $(mysql -N -e 'SELECT COUNT(*) FROM foyer.media_item') + 1 ))"
check "Nur Filme filtert"            "$(body $JAR '/bestand?type=movie&view=list' | grep -oP '(?<=head__count">)[0-9]+')" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE media_type='movie'")"
body $JAR "/eintrag/$ITEM" > /tmp/detail.html
check "Detailseite zeigt Staffeln"   "$(grep -c 'class="seasons"' /tmp/detail.html)" "1"
check "Detailseite zeigt Legende"    "$(grep -c 'class="legend"' /tmp/detail.html)" "1"
printf '  %-52s %s\n' "Zustände auf der Detailseite:" "$(grep -oP 'mark mark--\K[a-z]+' /tmp/detail.html | sort | uniq -c | tr '\n' ' ')"
check "Schnittstelle liefert JSON"   "$(body $JAR /api/activity | head -c 1)" "{"

echo
echo "== 5  Rollen: Antragsteller"
JARJ=/tmp/jar-bruno.txt
curl -s -c $JARJ -b $JARJ "$BASE/login" > /dev/null
TJ=$(grep foyer_csrf $JARJ | awk '{print $7}')
curl -s -o /dev/null -c $JARJ -b $JARJ -X POST "$BASE/login" -d "_token=$TJ&username=bruno&password=${PASSWORT:-einsehrlangespw}"
check "Antragsteller sieht die Übersicht"       "$(code $JARJ /)" "200"
check "Antragsteller sieht Anträge"             "$(code $JARJ /antraege)" "200"
check "Antragsteller sieht keine Warteschlange in der Navigation" \
      "$(body $JARJ / | grep -c 'href=./warteschlange.')" "0"
check "Suche auslösen wird verweigert" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" "$BASE/eintrag/$ITEM/suchen")" "403"
check "Ohne CSRF-Merkmal 403" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST "$BASE/antraege")" "403"

echo
echo "== 6  Antrag stellen und freigeben"
REQ=$(curl -s -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
  -d '{"id":"693134","quelle":"tmdb","tmdb_id":693134,"media_type":"movie","title":"Ein Testfilm","year":2024,"poster":"/t.jpg"}' "$BASE/antraege")
check "Antrag angelegt"            "$(echo "$REQ" | grep -c '"pending"')" "1"
check "Antrag steht in der Datenbank" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE status='pending'")" "1"
check "Doppelter Antrag wird erkannt" \
  "$(curl -s -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
     -d '{"id":"693134","quelle":"tmdb","media_type":"movie","title":"Ein Testfilm"}' "$BASE/antraege" | grep -c exists)" "1"

RID=$(mysql -N -e "SELECT id FROM foyer.request ORDER BY id DESC LIMIT 1")
JARA=/tmp/jar-anna.txt
curl -s -c $JARA -b $JARA "$BASE/login" > /dev/null
TA=$(grep foyer_csrf $JARA | awk '{print $7}')
curl -s -o /dev/null -c $JARA -b $JARA -X POST "$BASE/login" -d "_token=$TA&username=anna&password=${PASSWORT:-einsehrlangespw}"
check "Verwalter sieht die Warteschlange" "$(code $JARA /warteschlange)" "200"
check "Freigabe durch Verwalter" \
  "$(curl -s -c $JARA -b $JARA -X POST -H "X-CSRF-Token: $TA" "$BASE/antrag/$RID/freigeben" | grep -c approved)" "1"
check "Antrag ist freigegeben"       "$(mysql -N -e "SELECT status FROM foyer.request WHERE id=$RID")" "approved"
check "Eintrag wurde verknüpft"      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE id=$RID AND item_id IS NOT NULL")" "1"
check "Suche für den Antrag eingereiht" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.command WHERE name='SearchWanted' AND JSON_EXTRACT(body,'$.item_id') IS NOT NULL")" "1"

# Seit 0.27.0 sucht Entdecken nur noch beim Indexer, und der kennt keine
# Katalognummern. Ein Antrag ohne Kennung muss deshalb durchgehen — vorher
# antwortete er mit 422 «Es fehlt die Kennung des Titels», und damit war der
# Antragsweg für die Familie tot.
FREI=$(curl -s -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
  -d '{"id":"","quelle":"","media_type":"movie","title":"Ohne Katalognummer","year":2019}' "$BASE/antraege")
check "Antrag ohne Kennung wird angenommen" "$(echo "$FREI" | grep -c '\"pending\"')" "1"
check "Und ohne leere Kennung gespeichert" \
  "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE title='Ohne Katalognummer' AND metadata_id IS NULL")" "1"
check "Auch er wird als doppelt erkannt" \
  "$(curl -s -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
     -d '{"id":"","quelle":"","media_type":"movie","title":"Ohne Katalognummer","year":2019}' "$BASE/antraege" | grep -c exists)" "1"
check "Ein Antrag ohne Titel wird abgewiesen" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" \
     -H 'Content-Type: application/json' -d '{"id":"","quelle":"","media_type":"movie","title":""}' "$BASE/antraege")" "422"

FRID=$(mysql -N -e "SELECT id FROM foyer.request WHERE title='Ohne Katalognummer' LIMIT 1")
check "Freigabe legt trotzdem einen Eintrag an" \
  "$(curl -s -c $JARA -b $JARA -X POST -H "X-CSRF-Token: $TA" "$BASE/antrag/$FRID/freigeben" | grep -c approved)" "1"
check "Und verknüpft ihn" \
  "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE id=$FRID AND item_id IS NOT NULL")" "1"
mysql -e "DELETE FROM foyer.media_item WHERE title='Ohne Katalognummer';
          DELETE FROM foyer.request WHERE title='Ohne Katalognummer';"

# Ein Antrag aus Entdecken traegt die Kennungen, die der Indexer zum Release
# nennt. Der Name aus dem Release ist kein Katalogtitel; ohne Kennung fand der
# Metadatenabgleich nichts, und der Film blieb ohne Poster.
curl -s -o /dev/null -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
     -d '{"id":"","quelle":"","media_type":"movie","title":"Selbst ist der Koch - The Recipe","year":2009,"imdb_id":"1041829","tmdb_id":""}' \
     "$BASE/antraege"
check "Antrag aus Entdecken trägt die IMDb-Kennung" \
      "$(mysql -N -e "SELECT imdb_id FROM foyer.request WHERE title='Selbst ist der Koch - The Recipe'")" "tt1041829"
check "Derselbe Film unter anderem Releasenamen ist kein neuer Antrag" \
      "$(curl -s -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" -H 'Content-Type: application/json' \
         -d '{"id":"","quelle":"","media_type":"movie","title":"Selbst ist der Koch","year":2009,"imdb_id":"tt1041829"}' \
         "$BASE/antraege" | grep -c exists)" "1"
KRID=$(mysql -N -e "SELECT id FROM foyer.request WHERE imdb_id='tt1041829'")
curl -s -o /dev/null -c $JARA -b $JARA -X POST -H "X-CSRF-Token: $TA" "$BASE/antrag/$KRID/freigeben"
check "Der Eintrag bekommt die Kennung mit" \
      "$(mysql -N -e "SELECT i.imdb_id FROM foyer.request r JOIN foyer.media_item i ON i.id = r.item_id WHERE r.id=$KRID")" "tt1041829"
mysql -e "DELETE FROM foyer.media_item WHERE imdb_id='tt1041829'; DELETE FROM foyer.request WHERE id=$KRID;"

echo
echo "== 7  Einstellungen"
for pfad in /einstellungen/darstellung /einstellungen/allgemein /einstellungen/metadaten \
            /einstellungen/kalender /einstellungen/umwandlung /einstellungen/medien \
            /einstellungen/indexer /einstellungen/clients /einstellungen/profile \
            /einstellungen/benutzer /einstellungen/plex /system; do
    check "GET $pfad" "$(code $JAR "$pfad")" "200"
done
check "Verwalter kommt nicht an die Einstellungen" "$(code $JARA /einstellungen/allgemein)" "403"
for pfad in /einstellungen/metadaten /einstellungen/kalender /einstellungen/umwandlung; do
    check "Verwalter auch nicht an $pfad" "$(code $JARA "$pfad")" "403"
done
check "Antragsteller kommt nicht an die Einstellungen" "$(code $JARJ /einstellungen/benutzer)" "403"
check "Antragsteller sieht die Darstellung"       "$(code $JARJ /einstellungen/darstellung)" "200"

TA2=$(grep foyer_csrf $JAR | awk '{print $7}')
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/allgemein" \
     -d "_token=$TA2&instance_name=Foyer&recycle_bin_days=7&minimum_age_minutes=12&retention_days=0&import_extra_files=srt&rss_sync_enabled=1"
check "Allgemeine Einstellung gespeichert" "$(mysql -N -e "SELECT value FROM foyer.config WHERE name='minimum_age_minutes'")" "12"

# Seit 0.8.39 haben Metadaten, Kalender und Umwandlung eigene Reiter. Jeder
# speichert nur seine Felder: ein Schalter, der nicht im Formular steht, gilt
# nicht als aus.
cfg() { mysql -N -e "SELECT value FROM foyer.config WHERE name='$1'"; }
ALLG=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/allgemein")
check "Allgemein: ohne Metadaten, Kalender und Umwandlung" \
      "$(echo "$ALLG" | grep -cE 'name=\"(metadata_language|tmdb_api_key|kalender_region|ffprobe_path|umwandlung_aktiv)\"')" "0"
check "Die Reiterleiste kennt die drei neuen" \
      "$(echo "$ALLG" | grep -cE 'href=\"/einstellungen/(metadaten|kalender|umwandlung)\"')" "3"
TMDBLAENGE=$(cfg tmdb_api_key | tr -d '\n' | wc -c)
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/metadaten" \
     -d "_token=$TA2&metadata_language=fr-FR&tmdb_api_key=&omdb_api_key="
check "Metadaten: Sprache gespeichert" "$(cfg metadata_language)" "fr-FR"
check "Metadaten: leere Schlüssel lassen den alten" "$(cfg tmdb_api_key | tr -d '\n' | wc -c)" "$TMDBLAENGE"
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/metadaten" -d "_token=$TA2&metadata_language=de-DE"
METASEITE=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/metadaten")
check "Metadaten: je Quelle ein Prüfknopf" "$(echo "$METASEITE" | grep -c 'onclick=\"pruefeQuelle(this')" "3"
check "Metadaten: Quelle und Rückfall je Art" \
      "$(echo "$METASEITE" | grep -cE 'name=\"metadata_(provider|fallback)_(movie|series)\"')" "4"
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/kalender" -d "_token=$TA2&kalender_tage=120"
check "Kalender: Schalter aus heißt 0" "$(cfg kalender_filmtermine) $(cfg kalender_serienstarts) $(cfg kalender_tage)" "0 0 120"
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/kalender" \
     -d "_token=$TA2&kalender_tage=180&kalender_filmtermine=1&kalender_serienstarts=1"
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/allgemein" \
     -d "_token=$TA2&instance_name=Foyer&minimum_age_minutes=12&rss_sync_enabled=1"
check "Allgemein speichern lässt den Kalender an" "$(cfg kalender_filmtermine) $(cfg kalender_serienstarts) $(cfg kalender_tage)" "1 1 180"

curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/wurzelordner" \
     -d "_token=$TA2&path=/tmp/gibtsnicht&media_type=both"
check "Nicht vorhandener Wurzelordner abgelehnt" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.root_folder WHERE path='/tmp/gibtsnicht'")" "0"

curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/indexer" \
     -d "_token=$TA2&name=Zweiter&url=https://zwei.test&api_key=geheim&priority=30&enable_rss=1"
check "Indexer angelegt" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.indexer WHERE name='Zweiter'")" "1"

IID=$(mysql -N -e "SELECT id FROM foyer.indexer WHERE name='Zweiter'")
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/indexer" \
     -d "_token=$TA2&id=$IID&name=Zweiter&url=https://zwei.test&api_key=&priority=30"
check "Leerer Schlüssel lässt den alten stehen" \
      "$(mysql -N -e "SELECT JSON_UNQUOTE(JSON_EXTRACT(settings,'\$.api_key')) FROM foyer.indexer WHERE id=$IID")" "geheim"

curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/benutzer" \
     -d "_token=$TA2&username=neuling&display_name=Neuling&password=kurz&role=requester"
check "Zu kurzes Kennwort abgelehnt" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_user WHERE username='neuling'")" "0"

curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/benutzer" \
     -d "_token=$TA2&username=neuling&display_name=Neuling&password=einsehrlangespw&role=requester"
check "Konto angelegt" "$(mysql -N -e "SELECT role FROM foyer.app_user WHERE username='neuling'")" "requester"

# Die Seite gab jede Zeile von app_user als JSON an «Bearbeiten» — samt
# Kennwort-Hash und Plex-Merkmal im Quelltext.
mysql -e "UPDATE foyer.app_user SET plex_token='geheimesmerkmal' WHERE username='neuling'"
KONTEN=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/benutzer")
check "Die Benutzerseite zeigt keine Kennwort-Hashes" "$(echo "$KONTEN" | grep -c 'password_hash')" "0"
check "Und kein Plex-Merkmal" "$(echo "$KONTEN" | grep -c 'geheimesmerkmal')" "0"
check "Bearbeiten bekommt trotzdem, was es braucht" \
      "$(echo "$KONTEN" | grep -c '&quot;username&quot;:&quot;neuling&quot;')" "1"

PID=$(mysql -N -e "SELECT id FROM foyer.app_user WHERE username='konrad'")
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/benutzer" \
     -d "_token=$TA2&id=$PID&username=konrad&password=&role=requester"
check "Letzter Administrator behält seine Rolle" \
      "$(mysql -N -e "SELECT role FROM foyer.app_user WHERE id=$PID")" "admin"

QID=$(mysql -N -e "SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1")
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/profile" \
     -d "_token=$TA2&id=$QID&name=HD-1080p&cutoff_quality_id=20&upgrade_allowed=1&qualitaeten[]=14&qualitaeten[]=15"
check "Wunschqualität auf erlaubte begrenzt" \
      "$(mysql -N -e "SELECT cutoff_quality_id FROM foyer.quality_profile WHERE id=$QID")" "15"

curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/indexer" \
     -d "_token=$TA2&name=Zweiter&url=https://drei.test&api_key=x&priority=30"
check "Doppelter Indexername wird abgefangen" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.indexer WHERE name='Zweiter'")" "1"

echo
echo "== 8  Plex"
check "Antragsteller kommt nicht an die Plex-Einstellungen" "$(code $JARJ /einstellungen/plex)" "403"
check "Plex-Anmeldung ist ohne Sitzung erreichbar" \
      "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/login/plex")" "302"
check "Abgeschaltet leitet zur normalen Anmeldung" \
      "$(curl -s -o /dev/null -w '%{redirect_url}' "$BASE/login/plex" | grep -c '/login$')" "1"
check "Ohne Plex-Knopf auf der Anmeldeseite" \
      "$(curl -s "$BASE/login" | grep -c 'Mit Plex anmelden')" "0"

mysql -e "UPDATE foyer.config SET value='1' WHERE name IN ('plex_enabled','plex_login_enabled');"
check "Eingeschaltet erscheint der Knopf" \
      "$(curl -s "$BASE/login" | grep -c 'Mit Plex anmelden')" "1"
mysql -e "UPDATE foyer.config SET value='0' WHERE name IN ('plex_enabled','plex_login_enabled');"

TP=$(grep foyer_csrf $JAR | awk '{print $7}')
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/plex" \
     -d "_token=$TP&enabled=1&host=192.168.1.10&port=32400&update_library=1&watchlist=1"
check "Plex-Einstellungen gespeichert" \
      "$(mysql -N -e "SELECT value FROM foyer.config WHERE name='plex_host'")" "192.168.1.10"
check "Schalter gespeichert" \
      "$(mysql -N -e "SELECT value FROM foyer.config WHERE name='plex_watchlist'")" "1"
check "Nicht gesetzter Schalter steht auf aus" \
      "$(mysql -N -e "SELECT value FROM foyer.config WHERE name='plex_login_enabled'")" "0"

check "Nutzeruebernahme ohne Konto wird abgelehnt" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TP" \
         "$BASE/einstellungen/plex/nutzer")" "409"
mysql -e "UPDATE foyer.config SET value='0' WHERE name='plex_enabled'; UPDATE foyer.config SET value='' WHERE name='plex_host';"

echo
echo "== 7b  Beim Indexer suchen"

# Entdecken ist seit 0.27.0 die Indexersuche und sonst nichts. Der Katalog
# beantwortete «gibt es diesen Film?» — eine Frage, die auch jede Suchmaschine
# beantwortet. Gebraucht wird «kann ich ihn bekommen?», und das weiss nur der
# Indexer.
check "Entdecken ist die Indexersuche" "$(code $JAR '/entdecken')" "200"
check "Der Katalog ist verschwunden" \
      "$(curl -s -c $JAR -b $JAR "$BASE/entdecken" | grep -c 'Im Katalog')" "0"
check "Kein Umschalter mehr" \
      "$(curl -s -c $JAR -b $JAR "$BASE/entdecken" | grep -c 'wo=indexer')" "0"
check "Sie sagt, wozu sie da ist" \
      "$(curl -s -c $JAR -b $JAR "$BASE/entdecken" | grep -c 'was deine Indexer zu einem Begriff hergeben')" "1"

# Das Profil filtert die Suche, also muss es zur Wahl stehen — mit den
# Profilen aus den Einstellungen.
SEITE=$(curl -s -c $JAR -b $JAR "$BASE/entdecken")
check "Es gibt ein Auswahlfeld fuer das Profil" \
      "$(echo "$SEITE" | grep -oE 'name="profil"' | wc -l)" "1"
check "Jedes eingerichtete Profil steht darin" \
      "$(mysql -N -e "SELECT name FROM foyer.quality_profile" | while read -r n; do
             echo "$SEITE" | grep -qF ">$n<" && echo x; done | wc -l)" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.quality_profile")"
check "Auch ein Antragsteller darf nachsehen" "$(code $JARJ '/entdecken')" "200"

# Was in «In Bearbeitung» steht und nie kommt, muss sich loswerden lassen — sonst
# steht es dort für immer. Nach dem Löschen darf es auch im Bestand nicht mehr
# auftauchen.
TOKEN=$(grep foyer_csrf $JAR | awk '{print $7}')
TJ2=$(grep foyer_csrf $JARJ | awk '{print $7}')
WEGID=$(mysql -N -e "INSERT INTO foyer.media_item
    (media_type,title,sort_title,clean_title,year,quality_profile_id,monitored)
    VALUES ('movie','Wegdamit','wegdamit','wegdamit',2020,
            (SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1),1);
    SELECT LAST_INSERT_ID();")
mysql -e "INSERT INTO foyer.media_unit (item_id,monitored,air_date) VALUES ($WEGID,1,'2020-01-01');"

check "Der Titel steht in «In Bearbeitung»" \
      "$(curl -s -c $JAR -b $JAR "$BASE/fehlt" | grep -c "eintrag/$WEGID\"")" "1"
check "Und in der Bibliothek" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand?q=Wegdamit" | grep -c "eintrag/$WEGID\"")" "1"
check "Ein Antragsteller darf nicht löschen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST \
         -H "X-CSRF-Token: $TJ2" "$BASE/eintrag/$WEGID/loeschen")" "403"
check "Ohne CSRF-Merkmal auch nicht" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST "$BASE/eintrag/$WEGID/loeschen")" "403"
check "Der Verwalter löscht" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
         -d '{"dateien":"0"}' "$BASE/eintrag/$WEGID/loeschen" | grep -c geloescht)" "1"
check "Danach ist er aus «In Bearbeitung» verschwunden" \
      "$(curl -s -c $JAR -b $JAR "$BASE/fehlt" | grep -c "eintrag/$WEGID\"")" "0"
check "Und aus der Bibliothek" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand?q=Wegdamit" | grep -c "eintrag/$WEGID\"")" "0"
check "Ein zweites Löschen meldet 404" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         "$BASE/eintrag/$WEGID/loeschen")" "404"

# Eine einzelne Folge aufgeben lässt die Serie stehen.
SERID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' ORDER BY id LIMIT 1;")
FOLGE=$(mysql -N -e "SELECT u.id FROM foyer.media_unit u
    WHERE u.item_id=$SERID AND u.monitored=1
      AND NOT EXISTS (SELECT 1 FROM foyer.unit_file f WHERE f.unit_id=u.id) LIMIT 1;")
check "Eine Folge lässt sich aufgeben" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         "$BASE/folge/$FOLGE/nicht-suchen" | grep -c nicht_mehr_gesucht)" "1"
check "Sie wird nicht mehr überwacht" \
      "$(mysql -N -e "SELECT monitored FROM foyer.media_unit WHERE id=$FOLGE")" "0"
check "Die Serie bleibt in der Bibliothek" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE id=$SERID")" "1"
mysql -e "UPDATE foyer.media_unit SET monitored=1 WHERE id=$FOLGE;"

# Angaben aus der Datei: sie stehen erst seit 0.32.0 auf der Detailseite, und
# ohne die Auffrisch-Aufgabe blieben alle vor 0.32 eingelesenen Dateien stumm.
# Ein Eintrag mit genau EINER Datei: die Zahl der Blöcke haengt sonst daran,
# ob zufaellig eine Serie mit mehreren Folgen zuerst gefunden wird — und der
# Test schlug mal an und mal nicht, je nach Reihenfolge im Bestand.
MFID=$(mysql -N -e "SELECT i.id FROM foyer.media_item i JOIN foyer.media_file f ON f.item_id=i.id
                     WHERE f.media_info LIKE '%bildrate%'
                     GROUP BY i.id HAVING COUNT(*) = 1 LIMIT 1")
if [ -n "$MFID" ]; then
    SEITE=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$MFID")")
    check "Die Detailseite zeigt die Angaben aus der Datei" \
          "$(echo "$SEITE" | grep -c 'class="medien"')" "1"
    check "Und den Knopf zum Auffrischen" \
          "$(echo "$SEITE" | grep -c 'Angaben auffrischen')" "1"
    check "Der Knopf meldet Fehlschläge, statt neu zu laden" \
          "$(echo "$SEITE" | grep -c 'angabenAuffrischen')" "2"
    # Der Knopf frischt beides auf — sonst müsste der Benutzer wissen, welche
    # Angabe aus der Datei und welche aus der Quelle kommt.
    mysql -e "DELETE FROM foyer.command WHERE name IN ('RefreshMediaInfo','RefreshMetadata');"
    curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" "$BASE/eintrag/$MFID/medienangaben"
    check "Er reiht auch den Metadatenabgleich ein" \
          "$(mysql -N -e "SELECT COUNT(*) FROM foyer.command WHERE name='RefreshMetadata'")" "1"
    mysql -e "DELETE FROM foyer.command WHERE name IN ('RefreshMediaInfo','RefreshMetadata');"
    check "Auffrischen wird eingereiht" \
          "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
             "$BASE/eintrag/$MFID/medienangaben" | grep -c eingereiht)" "1"
    check "Ein Antragsteller darf das nicht" \
          "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ2" \
             "$BASE/eintrag/$MFID/medienangaben")" "403"
    mysql -e "DELETE FROM foyer.command WHERE name='RefreshMediaInfo';"
fi

# Die Aufgaben stehen als Kacheln, nach Zweck gruppiert. Der Anlass für den
# Umbau war nicht nur die Übersicht: die Liste kam aus scheduled_task, und eine
# Aufgabe ohne Zeitplan stand dort nie — «Medienangaben auffrischen» war
# deshalb auf der Seite unsichtbar, obwohl es sie längst gab.
SYS=$(curl -s -c $JAR -b $JAR "$BASE/system")
check "Es gibt eine Kachel je Aufgabe" \
      "$(echo "$SYS" | grep -oE 'class="auftrag[ \"]' | wc -l)" \
      "$(php -r 'require "vendor/autoload.php"; $n=0; foreach (App\Task\Registry::uebersicht() as $g) { $n += count($g["aufgaben"]); } echo $n;')"
check "Die drei Gruppen sind überschrieben" \
      "$(echo "$SYS" | grep -cE '<div class="eyebrow">(Zulauf|Bibliothek|Wartung)</div>')" "3"
check "Medienangaben auffrischen ist erreichbar" \
      "$(echo "$SYS" | grep -c 'aufgabe/RefreshMediaInfo')" "1"
# Aufgaben ohne Takt: sie laufen nur, wenn jemand sie anstoesst. Wie viele es
# sind, sagt die Registry gegen den Zeitplan — eine feste Zahl hier waere beim
# naechsten Zuwachs falsch.
check "Und als «von Hand» gekennzeichnet" \
      "$(echo "$SYS" | grep -c 'auftrag__takt--hand')" \
      "$(php -r 'require "vendor/autoload.php"; $n = 0;
          foreach (App\Task\Registry::uebersicht() as $g) { $n += count($g["aufgaben"]); }
          $s = require "config/config.php";
          $db = new App\Core\Database($s["db"]);
          echo $n - (int) $db->scalar("SELECT COUNT(*) FROM scheduled_task");')"
# GrabRelease braucht Parameter; ein Knopf dafür führte nur ins Leere.
check "Aufgaben mit Parametern stehen nicht darin" \
      "$(echo "$SYS" | grep -c 'GrabRelease')" "0"
check "Der neue Knopf reiht auch wirklich ein" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         "$BASE/aufgabe/RefreshMediaInfo" | grep -c '\"id\"')" "1"
mysql -e "DELETE FROM foyer.command WHERE name='RefreshMediaInfo' AND status='queued';"

# Die Anmeldeseite traegt den Bandverlauf des Logos. Der Kasten muss sich
# davon abheben — auf --veil mit 3,5 % Deckkraft und ohne Schatten verschwamm
# er mit dem Hintergrund.
LOGIN=$(curl -s "$BASE/login")
# Zeilenlisten stehen auf einer eigenen Flaeche. Die letzte Zeile darf keinen
# Strich mehr tragen — die Kante der Karte ist schon da.
CSSL=$(curl -s "$BASE/assets/app.css")
# Der Menuepunkt heisst «Filme & Serien». Das & muss im HTML als Entitaet
# stehen, sonst ist das Markup ungueltig — Twig escapt in {% block %} nur
# Variablen, nicht den festen Text darin.
LIB=$(curl -s -c $JAR -b $JAR "$BASE/bestand")
# «Fehlt noch» heisst jetzt «In Bearbeitung». Der Zustand einer einzelnen
# Folge heisst weiterhin «fehlt» — das ist etwas anderes als der Name der
# Seite, und auf der Detailseite waere «in Bearbeitung» schlicht falsch.
WANT=$(curl -s -c $JAR -b $JAR "$BASE/fehlt")
# Der Kalender zeigt Sendetermine UND Filmtermine. Letztere stehen bewusst
# nicht im Bestand: ein Eintrag ohne Wurzelordner und ohne Absicht stuende
# sonst prompt unter «In Bearbeitung».
mysql -e "DELETE FROM foyer.upcoming_release;
  INSERT INTO foyer.upcoming_release (tmdb_id, release_type, release_date, title, poster_path, popularity)
  VALUES (900001, 3, CURDATE(), 'Testkinostart', '/a.jpg', 180),
         (900002, 4, CURDATE(), 'Testdigital', '/b.jpg', 90);"
# Seit 0.8.29 auch Serienstarts, die nicht im Bestand sind. Vorher kannte der
# Kalender nur Serien aus dem Bestand.
mysql -e "DELETE FROM foyer.upcoming_series;
  INSERT INTO foyer.upcoming_series (tmdb_id, season, air_date, title, poster_path, popularity)
  VALUES (900101, 1, CURDATE(), 'Testserienstart', '/s.jpg', 33.7),
         (900102, 3, CURDATE(), 'Teststaffel', '/t.jpg', 90);"
KAL=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/kalender")")
check "Der Kalender antwortet" "$(code $JAR '/kalender')" "200"
# Leere Tage kosteten drei Viertel der Fläche für nichts.
check "Leere Tage werden nicht mehr gezeichnet" \
      "$(echo "$KAL" | grep -c 'kal__tag--leer')" "0"
check "Dafür kann man nach Art filtern" \
      "$(echo "$KAL" | grep -c 'data-filter=\"heim\"')" "1"
# Ein Filmtermin ohne Eintrag lässt sich vormerken.
check "Filmtermine tragen einen Vormerk-Knopf" \
      "$(echo "$KAL" | grep -c 'kal__vormerken')" "2"
check "Vormerken legt den Eintrag an" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
         -d '{"tmdb_id":900001}' "$BASE/kalender/vormerken" | grep -c vorgemerkt)" "1"
# Und zwar mit Erscheinungsdatum, damit vorher nicht gesucht wird.
check "Mit Erscheinungsdatum an der Einheit" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_unit u JOIN foyer.media_item i ON i.id=u.item_id
                       WHERE i.tmdb_id = 900001 AND u.air_date IS NOT NULL")" "1"
check "Ohne Kennung geht es nicht" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{}' "$BASE/kalender/vormerken")" "422"
mysql -e "DELETE FROM foyer.media_item WHERE tmdb_id = 900001;"
check "Er liefert ein Raster" "$(echo "$KAL" | grep -c 'id=\"kal\"')" "1"
check "Die Termine stecken als JSON darin" \
      "$(echo "$KAL" | grep -c 'id=\"kal-daten\"')" "1"
check "Kinostart ist dabei" "$(echo "$KAL" | grep -c 'Testkinostart')" "1"
check "Digitaltermin auch" "$(echo "$KAL" | grep -c 'Testdigital')" "1"
check "Beide Arten sind unterscheidbar" \
      "$(echo "$KAL" | grep -oE '\"art\":\"(kino|heim)\"' | sort -u | wc -l)" "2"
# Ein Filmtermin darf keinen Eintrag im Bestand anlegen.
check "Filmtermine landen nicht im Bestand" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE title IN ('Testkinostart','Testdigital')")" "0"
check "Die Aufgabe steht auf der Systemseite" \
      "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'aufgabe/UpcomingReleases')" "1"
check "Die Einstellungen kennen die Schwelle" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/kalender" | grep -c 'kalender_beliebtheit')" "2"
check "Serienstarts sind dabei" "$(echo "$KAL" | grep -c 'Testserienstart')" "1"
check "Als Start, nicht als Folge" "$(echo "$KAL" | grep -o '\"zustand\":\"start\"' | wc -l)" "2"
check "Mit der Staffel" "$(echo "$KAL" | grep -c 'Staffel 3')" "1"
check "Sie führen zur Suche beim Indexer" \
      "$(echo "$KAL" | grep -c 'data-url-entdecken="/entdecken"') $(echo "$KAL" | grep -c "urlEntdecken + '?art=series")" "1 1"
check "Die Legende nennt sie" "$(echo "$KAL" | grep -c 'kal__punkt--start')" "1"
check "Handy: Serienstarts ebenso" \
      "$(mitskripten "$(curl -s -A 'Mozilla/5.0 (Linux; Android 15)' -c $JAR -b $JAR "$BASE/kalender")" | grep -c "urlEntdecken + '?art=series")" "1"
mysql -e "INSERT INTO foyer.media_item (media_type, title, sort_title, clean_title, quality_profile_id, root_folder_id, tmdb_id)
  VALUES ('series','Teststaffel','teststaffel','teststaffel',(SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1),1,900102);"
check "Was im Bestand ist, steht dort und nicht zweimal" \
      "$(curl -s -c $JAR -b $JAR "$BASE/kalender" | grep -c 'Teststaffel')" "0"
mysql -e "DELETE FROM foyer.media_item WHERE tmdb_id = 900102 AND media_type = 'series';"
check "Die Einstellungen kennen die Serienstarts" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/kalender" | grep -c 'name=\"kalender_serienstarts\"')" "1"
mysql -e "DELETE FROM foyer.upcoming_release;"

# Auf der Detailseite: Bewertung, Besetzung und die Farbe aus dem Poster.
DID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE people IS NOT NULL ORDER BY id LIMIT 1")
if [ -n "$DID" ]; then
    DET=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$DID")")
    # Jede Quelle nennt ihre Bewertung anders; gezeigt werden alle, die da sind.
    mysql -e "UPDATE foyer.media_item SET ratings = '{\"imdb\":{\"value\":6.8,\"votes\":81234},
        \"tmdb\":{\"value\":7.4},\"publikum\":{\"value\":6.2}}' WHERE id = $DID;"
    DETW=$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$DID")
    check "Alle Bewertungen stehen am Titel" "$(echo "$DETW" | grep -c 'wertung__zahl')" "3"
    check "Mit ihrer Quelle davor" "$(echo "$DETW" | grep -c 'wertung__quelle')" "3"
    # «6,2» ohne Quelle sagt nichts: IMDb und Kritik meinen selten dasselbe.
    check "IMDb steht vorn" \
          "$(echo "$DETW" | grep -oE 'wertung__quelle\">[^<]*' | head -1 | sed 's/.*>//')" "IMDb"
    check "Regie und Drehbuch stehen da" "$(echo "$DET" | grep -c 'detail__mannschaft')" "1"
    # Die Besetzung gehört zum Titel, nicht zum Bestand — sie steht im Kopf.
    check "Die Besetzung steht im Kopf" "$(echo "$DET" | grep -c 'besetzung--kopf')" "1"
    check "Und nicht mehr unter der Dateiliste" \
          "$(echo "$DET" | grep -c 'eyebrow\">Besetzung')" "0"
    # Fertige Adressen gehen direkt, Plex-Pfade über die Weiterreichung.
    mysql -e "UPDATE foyer.media_item SET people='{\"cast\":[{\"name\":\"Mit Adresse\",\"rolle\":\"A\",\"bild\":\"https://metadata-static.plex.tv/a.jpg\"},{\"name\":\"Mit Pfad\",\"rolle\":\"B\",\"bild\":\"s:/library/metadata/1/role/2\"},{\"name\":\"Ohne Bild\",\"rolle\":\"C\",\"bild\":null}]}' WHERE id=$DID;"
    BILD=$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$DID")
    check "Fertige Adressen gehen direkt hinaus" \
          "$(echo "$BILD" | grep -c 'src="https://metadata-static.plex.tv/a.jpg"')" "1"
    # Mit Breite: bis 0.8.11 kamen Darstellerbilder von Plex in Originalgröße.
    check "Plex-Pfade laufen über die Weiterreichung" \
          "$(echo "$BILD" | grep -c 'src="/plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F1%2Frole%2F2&amp;breite=185"')" "1"
    # Der Anfangsbuchstabe ist ganz entfallen: er sagte nichts, was der Name
    # darunter nicht schon sagt, und sah aus wie ein Fehler.
    check "Ohne Bild bleibt die Fläche leer" \
          "$(echo "$BILD" | grep -c 'besetzung__initialen')" "0"
    # Der Anfangsbuchstabe ist der Rückfall, nicht der Vorlauf: wo ein Bild
    # erwartet wird, bleibt er verborgen. Sonst blitzte er bei jedem Laden auf
    # und wurde dann überdeckt — das sah nach Fehler aus, wo keiner war.
    #
    # Feste Testdaten statt abgeleiteter Zahlen: einer mit Bild, einer ohne.
    mysql -e "UPDATE foyer.media_item SET people = '{\"cast\":[
        {\"name\":\"Mit Bild\",\"rolle\":\"A\",\"bild\":\"https://image.tmdb.org/t/p/w185/x.jpg\"},
        {\"name\":\"Ohne Bild\",\"rolle\":\"B\",\"bild\":null}],
        \"crew\":[{\"name\":\"Die Regie\",\"aufgabe\":\"Director\"}]}' WHERE id = $DID;"
    DETB=$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$DID")
    # Der Anfangsbuchstabe ist ganz entfallen: er sagte nichts, was der Name
    # darunter nicht schon sagt, und sah aus wie ein Fehler. Es bleibt eine
    # leere Fläche.
    check "Kein Anfangsbuchstabe mehr" \
          "$(echo "$DETB" | grep -c 'besetzung__initialen')" "0"
    check "Wo ein Bild kommt, wird es eingeblendet" \
          "$(echo "$DETB" | grep -c 'class=\"besetzung__bild besetzung__bild--erwartet\"')" "1"
    # Schlägt das Laden fehl, muss der Buchstabe wieder auftauchen.
    check "Bei einem Ladefehler kommt er zurück" \
          "$(echo "$DETB" | grep -cF "closest('.besetzung__bild')")" "1"
    check "Beim Poster genauso" \
          "$(echo "$DETB" | grep -cF "querySelector('.card__empty')")" "1"

# Eingeblendet wird nur, was auch einen onload-Behandler trägt. Als Regel auf
# «.card__art img» war sie zu weit gefasst: dieselbe Fläche gibt es im Bestand,
# auf der Übersicht und beim Zuordnen, und dort blieb jedes Poster unsichtbar,
# weil ihm niemand die Klasse gab.
check "Die Einblende-Regel hängt nicht an der Posterfläche" \
      "$(curl -s "$BASE/assets/app.css" | grep -c '^\.card__art img { opacity')" "0"
for SEITE in "/bestand?view=poster" "/"; do
    HAT=$(curl -s -c $JAR -b $JAR "$BASE$SEITE" | grep -c 'bild--einblenden')
    check "Poster auf $SEITE werden nicht eingeblendet" "$HAT" "0"
done
    check "Alle Darsteller werden gezeigt" \
          "$(echo "$DETB" | grep -c 'besetzung__person')" "2"
    # Die Farbe wird im Browser gerechnet; im HTML steht nur das Skript dafür.
    check "Die Farbberechnung ist eingebaut" "$(echo "$DET" | grep -c 'titelfarbe')" "1"
    # Ohne crossorigin ist die Zeichenfläche verdorben und das Auslesen wirft,
    # egal welche Kopfzeilen der Bildserver schickt.
    check "Sie liest aus einem eigenen Bild mit CORS" \
          "$(echo "$DET" | grep -c "crossOrigin = 'anonymous'")" "1"
    # Das sichtbare Poster bleibt unangetastet: erlaubt ein Server kein CORS,
    # soll die Farbe ausfallen und nicht das Bild.
    check "Das sichtbare Poster trägt es nicht" \
          "$(echo "$DET" | grep -c 'card__art.*crossorigin')" "0"
    # Die Farbe muss aufs Wurzelelement, sonst erreicht sie nur den Kasten und
    # nicht den Seitenhintergrund.
    check "Sie landet auf dem Wurzelelement" \
          "$(echo "$DET" | grep -c 'documentElement.style.setProperty')" "1"
    check "Und färbt auch die Seite" \
          "$(echo "$DET" | grep -c "classList.add('gefaerbt')")" "1"
    check "Der Kopf kommt ungefärbt vom Server" \
          "$(echo "$DET" | grep -c '<div class=\"detail\" id=\"detail\">')" "1"
fi
CSSF=$(curl -s "$BASE/assets/app.css")
check "Das Stylesheet kennt die Titelfarbe" "$(echo "$CSSF" | grep -c 'detail--gefaerbt')" "2"
# Drei Regeln: dunkel, hell, und das automatische Thema. Fehlt eine, ist der
# Guss in einem Thema entweder gar nicht da oder viel zu grell.
check "Der Seitenguss gilt in allen Themen" \
      "$(echo "$CSSF" | grep -c 'body.gefaerbt::before')" "3"

# Bei einer Serie ist die Frage nicht «dieses Release?», sondern «welche
# Folgen?». Der Knopf heisst deshalb anders und oeffnet die Auswahl.
ENT=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/entdecken")")
check "Die Auswahl steckt in der Seite" "$(echo "$ENT" | grep -c 'id=\"blende\"')" "1"
check "Sie startet verborgen" "$(echo "$ENT" | grep -c 'id=\"blende\" hidden')" "1"
check "Serientreffer öffnen sie" "$(echo "$ENT" | grep -c 'staffelauswahl(serie)')" "1"
check "Der dritte Zustand des Hakens ist da" "$(echo "$ENT" | grep -c 'indeterminate')" "1"
check "Das Stylesheet kennt den Dialog" \
      "$(curl -s "$BASE/assets/app.css" | grep -c '^\.wahl {')" "1"
# Ohne Titel oder ohne Auswahl darf nichts entstehen.
check "Ohne Titel keine Staffelliste" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{}' "$BASE/entdecken/staffeln")" "422"
check "Ohne Auswahl keine Aufnahme" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{"title":"X"}' "$BASE/entdecken/serie")" "422"
check "Ein Antragsteller darf beides nicht" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ2" \
         "$BASE/entdecken/serie")" "403"

# Die Staffelauswahl ist von beiden Seiten erreichbar: beim Aufnehmen aus
# «Entdecken» und nachtraeglich von der Detailseite. Ohne den zweiten Weg
# liesse sich eine abgewaehlte Staffel nie wieder holen.
SERID3=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' ORDER BY id LIMIT 1")
DETS=$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$SERID3")
check "Die Detailseite bietet «Staffeln ändern»" "$(echo "$DETS" | grep -c 'Staffeln ändern')" "1"
check "Und bindet die Auswahl ein" "$(echo "$DETS" | grep -c 'id=\"blende\"')" "1"
# Bei einem Film waere der Knopf sinnlos.
MOVID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='movie' ORDER BY id LIMIT 1")
check "Bei einem Film nicht" \
      "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$MOVID" | grep -c 'Staffeln ändern')" "0"
check "Eine unbekannte Serie gibt es nicht" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{"item_id":999999}' "$BASE/entdecken/staffeln")" "404"

# Poster unter Entdecken (0.8.16): je Werk einmal geholt, danach aus dem
# Zwischenspeicher. Was dort liegt, kommt ohne TMDB als Bildadresse zurueck,
# seit 0.8.17 am Schreibtisch in w342 und mit Titel und Jahr.
VORRAT="var/cache/poster-$(php -r 'echo sha1("tmdb:movie:777777");').json"
echo '{"pfad":"/vorrat.jpg","tmdb_id":777777,"titel":"Der Vorrat","jahr":2020}' > "$VORRAT"
WERK='{"werke":[{"schluessel":"w0123456789ab","art":"movie","titel":"Vorrat","jahr":2020,"tmdb_id":777777}]}'
check "Poster nachladen braucht das Merkmal" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST \
         -H 'Content-Type: application/json' -d "$WERK" "$BASE/entdecken/poster")" "403"
check "Ohne gültiges Werk gibt es nichts nachzuladen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{"werke":[{"schluessel":"x\"><b>"}]}' "$BASE/entdecken/poster")" "422"
POSTERANTWORT=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
         -d "$WERK" "$BASE/entdecken/poster")
check "Ein gemerktes Poster kommt als Bildadresse" \
      "$(echo "$POSTERANTWORT" | grep -c '"w0123456789ab":"https://image.tmdb.org/t/p/w342/vorrat.jpg"')" "1"
check "Mit Titel und Jahr für den Kopf des Werkblocks" \
      "$(echo "$POSTERANTWORT" | grep -c '"angaben":{"w0123456789ab":{"titel":"Der Vorrat","jahr":2020}}')" "1"
check "Antragsteller dürfen das auch" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ2" \
         -H 'Content-Type: application/json' -d "$WERK" "$BASE/entdecken/poster")" "200"
rm -f "$VORRAT"

# TMDB verlangt für die Nutzung seiner Schnittstelle das Logo, den Satz «not
# endorsed or certified» gut sichtbar, und beides in einem «Über»-Bereich.
UEB=$(curl -s -c $JAR -b $JAR "$BASE/ueber")
# Die Handyansicht ist eine eigene Ordnung, kein zusammengeschobener
# Schreibtisch. Entschieden wird ueber einen Keks, den ein Skript nach der
# Fensterbreite setzt — nicht ueber die Kennung des Browsers.
HJAR=/tmp/foyer-handy.txt
cp $JAR $HJAR
printf '127.0.0.1\tFALSE\t/\tFALSE\t0\tfoyer_ansicht\thandy\n' >> $HJAR

for SEITE in "/" "/bestand" "/kalender" "/fehlt" "/mehr"; do
    HTML=$(curl -s -c $HJAR -b $HJAR "$BASE$SEITE")
    check "Handy: $SEITE hat die Leiste unten" "$(echo "$HTML" | grep -c 'class=\"tabbar\"')" "1"
    check "Handy: $SEITE hat keine Seitenleiste" "$(echo "$HTML" | grep -c 'class=\"rail\"')" "0"
done

# Auf der Detailseite stehen die Merkmale unter dem Bild, auf dem Seiten-
# hintergrund. In Weiss waren sie dort im hellen Schema unsichtbar.
FILM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type = 'movie' ORDER BY id LIMIT 1")
check "Handy: Merkmale der Detailseite in Textfarbe" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$FILM" | grep -c 'held__chips held__chips--inhalt')" "1"

# «Staffel verwerfen» steht auch an den offenen Folgen, und die Funktion dazu
# ist geladen. Vorher lag sie nur im Skript der pausierten Liste, und dort
# erschien der Knopf nie, weil der Liste die Staffelkennung fehlte.
FEHLT=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/fehlt")")
check "In Bearbeitung: «Staffel verwerfen» an offenen Folgen" \
      "$(echo "$FEHLT" | grep -c 'onclick="staffelVerwerfen(this)"' | awk '{print ($1 > 0) ? "ja" : "nein"}')" "ja"
check "Und die Funktion dazu ist geladen" "$(echo "$FEHLT" | grep -c 'async function staffelVerwerfen')" "1"

# Quellenangabe TMDB: nur bei Eintraegen, deren Angaben von TMDB stammen. Bei
# Eintraegen aus Plex waere sie falsch.
TMDB_ID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE metadata_source = 'tmdb' AND tmdb_id IS NOT NULL ORDER BY id LIMIT 1")
OHNE_ID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE metadata_source IS NULL OR metadata_source <> 'tmdb' ORDER BY id LIMIT 1")
check "Detailseite: TMDB als Quelle, wo die Angaben von TMDB stammen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$TMDB_ID" | grep -c 'class="detail__quelle" href="https://www.themoviedb.org/')" "1"
check "Und nicht, wo sie von anderswo stammen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$OHNE_ID" | grep -c 'detail__quelle')" "0"
check "Handy: dieselbe Angabe unter der Beschreibung" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$TMDB_ID" | grep -c 'class="dtl__quelle"')" "1"

# Startbild und Vorspann: Android baut sein Startbild aus dem Manifest. Dort
# stand noch das alte F mit dem Play-Knopf.
MANIFEST=$(curl -s "$BASE/manifest.webmanifest")
check "Manifest: Symbol in 192 px" "$(echo "$MANIFEST" | grep -c '/assets/icon-192.png')" "1"
check "Manifest: maskierbare Fassung für Android" "$(echo "$MANIFEST" | grep -c '"maskable"')" "1"
check "Symbole in der angegebenen Größe" \
      "$(php -r 'foreach ([192, 512, 180] as $g) { echo getimagesize("public/assets/icon-$g.png")[0], " "; }')" "192 512 180 "
check "Logo in hoher Auflösung" "$(php -r 'echo getimagesize("public/assets/logo.webp")[0];')" "1200"
# Die Leiste zeigt es 176 px breit, der Fernseher 46 px hoch: dafür reicht die
# kleine Fassung, 38 statt 175 KB beim ersten Laden.
check "Die Leiste nimmt die kleine Fassung" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand" | grep -c 'assets/logo-klein.webp')" "1"
check "Die kleine Fassung ist 480 px breit" "$(php -r 'echo getimagesize("public/assets/logo-klein.webp")[0];')" "480"
check "Handy: Vorspann liegt als Vorlage bereit" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/" | grep -c 'id="fy-start-vorlage"')" "1"
check "Schreibtisch: kein Vorspann" "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'fy-start-vorlage')" "0"
# Die Symbole unter neuer Adresse, das Manifest ohne Zwischenspeicher: sonst
# baute Android sein Startbild weiter aus dem alten F mit Play-Knopf.
check "Manifest: Symbole mit Programmversion in der Adresse" \
      "$(echo "$MANIFEST" | grep -c 'icon-[0-9]*\.png?v=')" "3"
check "Manifest wird nicht zwischengespeichert" \
      "$(grep -A4 '<location path="manifest.webmanifest">' public/web.config | grep -c 'DisableCache')" "1"
check "Handy: Startsymbol mit Programmversion" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/" | grep -c 'icon-180.png?v=')" "1"

# Posterreihen am Handy: das erste Poster steht unter der Überschrift, nicht an
# der Kante. Ohne scroll-padding rastete der Browser es an der Kante ein.
check "Handy: Posterreihen rasten mit Abstand zur Kante ein" \
      "$(grep -A8 '^\.reihe__band {' public/assets/app.css | grep -c 'scroll-padding-inline: 1rem')" "1"

# Posterraster am Handy: drei gleich breite Spalten. Mit «1fr» machte ein langes
# Wort wie «Professorentausch» seine Spalte breiter und die übrigen schmaler.
check "Handy: Posterraster mit gleich breiten Spalten" \
      "$(grep -c '^\.raster { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr))' public/assets/app.css)" "1"
check "Handy: lange Wörter im Titel werden getrennt" \
      "$(grep -A7 '^\.kachel__titel {' public/assets/app.css | grep -c 'overflow-wrap: anywhere; -webkit-hyphens: auto; hyphens: auto')" "1"

# Anträge ohne eigenes Poster zeigen das des Eintrags, auch wenn es aus Plex
# stammt. Anträge aus der Plex-Merkliste haben nie eins; die Seite blieb leer.
ADMIN_ID=$(mysql -N -e "SELECT id FROM foyer.app_user WHERE role = 'admin' ORDER BY id LIMIT 1")
TMDB_FILM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE images LIKE '%poster%' AND media_type = 'movie' ORDER BY id LIMIT 1")
PLEX_FILM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type = 'movie' AND id <> $TMDB_FILM ORDER BY id LIMIT 1")
PLEX_ALT=$(mysql -N -e "SELECT COALESCE(images, 'NULL') FROM foyer.media_item WHERE id = $PLEX_FILM")
mysql -e "UPDATE foyer.media_item SET images = '{\"poster\":\"s:/library/metadata/77/thumb/1\"}' WHERE id = $PLEX_FILM"
VORHER=$(curl -s -c $HJAR -b $HJAR "$BASE/antraege" | grep -c 'src="https://image.tmdb.org/t/p/w185/')
mysql -e "INSERT INTO foyer.request (media_type, title, year, requested_by, status, item_id)
          VALUES ('movie', 'UI-Antrag TMDB', 2020, $ADMIN_ID, 'approved', $TMDB_FILM),
                 ('movie', 'UI-Antrag Plex', 2020, $ADMIN_ID, 'pending', $PLEX_FILM)"
ANTRAEGE_H=$(curl -s -c $HJAR -b $HJAR "$BASE/antraege")
check "Handy: Antrag ohne Poster zeigt das des Eintrags" \
      "$(( $(echo "$ANTRAEGE_H" | grep -c 'src="https://image.tmdb.org/t/p/w185/') - VORHER ))" "1"
check "… auch aus Plex, über den Bildweg" "$(echo "$ANTRAEGE_H" | grep -c 'plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F77')" "1"
check "Schreibtisch ebenso" "$(curl -s -c $JAR -b $JAR "$BASE/antraege" | grep -c 'plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F77')" "1"
mysql -e "DELETE FROM foyer.request WHERE title LIKE 'UI-Antrag %'"
if [ "$PLEX_ALT" = "NULL" ]; then mysql -e "UPDATE foyer.media_item SET images = NULL WHERE id = $PLEX_FILM";
else mysql -e "UPDATE foyer.media_item SET images = '$PLEX_ALT' WHERE id = $PLEX_FILM"; fi

# Handy, Detailseite ohne Bild (ein Eintrag ohne Metadaten): Der leere Kopf zog
# Titel und «Alles suchen» unter die Kopfzeile, die Seite begann mitten in den
# Knoepfen und sah kaputt aus.
OHNEBILD=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE images IS NULL AND metadata_id IS NULL ORDER BY id LIMIT 1")
SEITE_OB=$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$OHNEBILD")
check "Handy ohne Bild: kein leerer Kopf" "$(echo "$SEITE_OB" | grep -c 'class="dtl__held"')" "0"
check "… der Titel ragt nicht nach oben" "$(echo "$SEITE_OB" | grep -c 'dtl__unten--ohnebild')" "1"
check "… und es steht da, warum Poster und Beschreibung fehlen" "$(echo "$SEITE_OB" | grep -c 'class="note dtl__ohnequelle"')" "1"
check "… ohne den Rohwert «unknown»" "$(echo "$SEITE_OB" | grep -c '<span>unknown</span>')" "0"
MITBILD=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE images LIKE '%backdrop%' ORDER BY id LIMIT 1")
check "Mit Bild bleibt der Kopf" "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$MITBILD" | grep -c 'class="dtl__held"')" "1"

# Das Logo in der Kopfzeile lag über allem. Es ist entfallen; wohin es führte,
# weiß ohnehin jeder, der die Leiste unten sieht.
for SEITE in "/" "/bestand" "/kalender" "/mehr"; do
    check "Handy: kein Logo in der Kopfzeile von $SEITE" \
          "$(curl -s -c $HJAR -b $HJAR "$BASE$SEITE" | grep -c 'assets/mark.png')" "0"
done
# Die klebende Kopfzeile ist über einem Titelbild durchsichtig — ohne eines
# scrollte der Inhalt sonst sichtbar unter ihr hindurch.
check "Handy: Kopfzeile fest, wo kein Titelbild ist" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/bestand" | grep -c 'h__kopf--fest')" "1"
check "Handy: durchsichtig, wo eines ist" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/" | grep -c 'h__kopf--ueber')" "1"
# «szene» und «poster» als Felder gab es nie — das Titelbild erschien deshalb
# nirgends.
check "Handy: das Titelbild wird aufgelöst" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/" | grep -c 'class=\"held\"')" "1"

# Seit 0.7 gibt es keinen Vorspann mehr: das Logo setzt sich auf der
# Anmeldeseite selbst zusammen, während das Formular schon benutzbar ist.
VOR=$(mitskripten "$(curl -s -H 'User-Agent: Mozilla/5.0 (Linux; Android 15)' "$BASE/login")")
check "Kein Vorspann mehr auf der Anmeldeseite" "$(echo "$VOR" | grep -ci 'vorspann')" "0"
check "Am Schreibtisch auch nicht" "$(curl -s "$BASE/login" | grep -ci 'vorspann')" "0"
check "Der Baustein ist entfernt" "$([ -f templates/_vorspann.twig ] && echo da || echo weg)" "weg"
check "Die Animation ist entfernt" \
      "$([ -f public/assets/intro.webp ] || [ -f public/assets/intro.jpg ] && echo da || echo weg)" "weg"
check "Das Logo setzt sich auf der Seite zusammen" "$(echo "$VOR" | grep -c 'class=\"login__logo\"')" "1"
# Seit 0.7.5 gibt es wieder einen Vorspann, aber nur beim Start der installierten
# App am Handy und nur als inaktive Vorlage im Markup. Sichtbar steht das Logo
# hinter der Anmeldung weiterhin nicht.
check "Hinter der Anmeldung steht es nur in der Vorlage des Vorspanns" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/" | sed '/<template id="fy-start-vorlage">/,/<\/template>/d' | grep -c 'login__logo')" "0"
# Die Wartezeit der Bremse zählt die Seite selbst herunter; das Markup dafür
# steht nur, wenn wirklich gewartet werden muss.
check "Ohne Sperre kein Countdown" "$(echo "$VOR" | grep -c 'data-warte=')" "0"
check "Das Kennwort lässt sich zeigen" "$(echo "$VOR" | grep -c 'class=\"login__auge\"')" "1"
check "Die Feststelltaste wird gemeldet" "$(echo "$VOR" | grep -c 'CapsLock')" "1"
# «Bewegung reduzieren» gibt es nicht zum Spaß.
check "Bei reduzierter Bewegung steht alles still" \
      "$(curl -s "$BASE/assets/app.css" | grep -A 1 'prefers-reduced-motion: reduce' | grep -c 'animation: none !important')" "1"

# Derselbe Fehler wie in 0.46.1 am Schreibtisch: der Anfangsbuchstabe lag
# unter dem Bild und blitzte bei jedem Laden auf.
mysql -e "UPDATE foyer.media_item SET people = '{\"cast\":[
    {\"name\":\"Mit Bild\",\"rolle\":\"A\",\"bild\":\"https://image.tmdb.org/t/p/w185/x.jpg\"},
    {\"name\":\"Ohne Bild\",\"rolle\":\"B\",\"bild\":null}],
    \"crew\":[{\"name\":\"Regie\",\"aufgabe\":\"Director\"}]}' WHERE id = $DID;"
HDET=$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$DID")
# Bei einer langen Serie stünden sonst Hunderte Folgen untereinander, und man
# scrollt an allem vorbei, was man sucht.
# Eine eigene Wegwerfserie: die Folgen einer vorhandenen zu ersetzen nimmt
# einem späteren Test die Daten weg, auf die er sich stützt.
# Und «mysql -e» ohne Datenbank findet die Zählertabellen nicht.
mysql foyer -e "DELETE FROM media_item WHERE title = 'Faltprobe';
    INSERT INTO media_item (media_type, title, sort_title, clean_title, year,
                            quality_profile_id, root_folder_id, monitored, added_at)
    VALUES ('series', 'Faltprobe', 'faltprobe', 'faltprobe', 2020, 1, 1, 1, NOW());"
SERL=$(mysql -N foyer -e "SELECT id FROM media_item WHERE title = 'Faltprobe'")
mysql foyer -e "SET SESSION sql_mode='';
    INSERT INTO media_group (item_id, number, title)
      SELECT $SERL, seq, CONCAT('Staffel ', seq) FROM seq_1_to_12;
    INSERT INTO media_unit (item_id, group_id, number, monitored)
      SELECT $SERL, g.id, s.seq, 1 FROM media_group g, seq_1_to_20 s
       WHERE g.item_id = $SERL;"
LANG=$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$SERL")
check "Handy: Folgen sind nach Staffeln gefaltet" \
      "$(echo "$LANG" | grep -oE '<div class=\"staffelblock' | wc -l)" "24"
# Eine Regel, die im häufigsten Fall das Gegenteil bewirkt, ist keine: der
# erste Entwurf klappte Staffeln mit fehlenden Folgen auf — bei einer frisch
# aufgenommenen Serie also alle.
check "Handy: bei vielen Folgen ist alles zu" \
      "$(echo "$LANG" | grep -c 'staffelblock staffelblock--offen')" "0"
check "Handy: jede Staffel zeigt ihren Stand" \
      "$(echo "$LANG" | grep -c 'staffelblock__balken')" "12"

# Bei wenigen Folgen bringt das Falten nichts.
mysql foyer -e "DELETE FROM media_unit WHERE item_id = $SERL AND group_id NOT IN
    (SELECT id FROM (SELECT id FROM media_group
      WHERE item_id = $SERL AND number <= 1) AS g);"
check "Handy: bei wenigen Folgen steht alles offen" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$SERL" \
         | grep -c 'staffelblock staffelblock--offen')" "1"

MOVL=$(mysql -N foyer -e "SELECT id FROM media_item WHERE media_type = 'movie' ORDER BY id LIMIT 1")
check "Handy: ein Film bekommt keine Staffeln" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$MOVL" \
         | grep -oE '<div class=\"staffelblock' | wc -l)" "0"
mysql foyer -e "DELETE FROM media_item WHERE id = $SERL;"

# Das Qualitätsprofil war eine reine Anzeige — auch am Schreibtisch. Wer sich
# beim Aufnehmen vertippt hatte, musste löschen und neu anlegen, dabei ist die
# Wunschqualität der Grund, aus dem Foyer überhaupt sucht.
check "Das Profil lässt sich am Schreibtisch ändern" \
      "$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$DID")" | grep -c 'chipwahl')" "2"
check "Auf dem Telefon auch" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$DID" | grep -c 'class=\"profilwahl\"')" "1"

PROFALT=$(mysql -N foyer -e "SELECT quality_profile_id FROM media_item WHERE id=$DID")
PROFNEU=$(mysql -N foyer -e "SELECT id FROM quality_profile WHERE id <> $PROFALT LIMIT 1")
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
     -H 'Content-Type: application/json' -d "{\"profile_id\":$PROFNEU}" \
     "$BASE/eintrag/$DID/profil"
check "Der Wechsel kommt an" \
      "$(mysql -N foyer -e "SELECT quality_profile_id FROM media_item WHERE id=$DID")" "$PROFNEU"
# Ohne die Suche läge die Änderung bis zum nächsten planmäßigen Lauf wirkungslos herum.
check "Und stösst gleich eine Suche an" \
      "$([ "$(mysql -N foyer -e "SELECT COUNT(*) FROM command WHERE name='SearchWanted'
              AND JSON_EXTRACT(body,'\$.item_id') = $DID")" -ge 1 ] && echo ja)" "ja"
check "Ein unbekanntes Profil wird abgewiesen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{"profile_id":999999}' \
         "$BASE/eintrag/$DID/profil")" "422"
mysql foyer -e "UPDATE media_item SET quality_profile_id = $PROFALT WHERE id = $DID;"

# Aus der Warteschlange nehmen ging auf dem Telefon gar nicht. Dafuer braucht
# es einen Auftrag; er wird gleich wieder weggeraeumt.
auftrag_anlegen
check "Handy: die Warteschlange lässt sich leeren" \
      "$([ "$(curl -s -c $HJAR -b $HJAR "$BASE/warteschlange" \
             | grep -c 'onclick="ausWarteschlange(this)"')" -ge 1 ] && echo ja)" "ja"
auftrag_weg

# Bei ZWEI Indexern sind «auch_bei» und «fehler» gefüllte Listen. Sie als Text
# auszugeben ergibt «Array to string conversion» — mit einem Indexer sind beide
# leer, deshalb fiel es nie auf. Genau daran scheiterte die Suche nach einer
# Serie auf dem Telefon mit einem 500er.
check "Handy: auch_bei wird als Liste behandelt" \
      "$(grep -c 'auch_bei|join\|auch_bei|length' templates/handy/discover_indexer.twig)" "2"
check "Handy: fehler ebenfalls" \
      "$(grep -c 'for f in fehler' templates/handy/discover_indexer.twig)" "1"
check "Handy: nirgends als Text verkettet" \
      "$(grep -cE '~ t\.auch_bei[^|]|\{\{ fehler \}\}' templates/handy/discover_indexer.twig)" "0"

# Ohne Profilwahl sucht Foyer immer mit dem Vorgabeprofil — man kann dann nicht
# gezielt nach UHD suchen, obwohl genau das der Zweck ist.
# Die Trefferliste ist gruppiert und beurteilt statt einer flachen Tabelle.
ENTD=$(curl -s -c $JAR -b $JAR "$BASE/entdecken?q=test")
# Filter und Sortierung stehen im Zweig für vorhandene Treffer; ohne
# eingerichteten Indexer wird der nie erreicht. Geprüft wird die Vorlage.
check "Entdecken hat Filterknöpfe" \
      "$(grep -c 'id=\"entdfilter\"' templates/discover_indexer.twig)" "1"
check "Und eine wählbare Sortierung" \
      "$(grep -c 'id=\"entdsort\"' templates/discover_indexer.twig)" "1"
check "Jeder Treffer bekommt ein Urteil" \
      "$(vorlage templates/discover_indexer.twig | grep -c 'trf__urteil--')" "1"
check "Die alte Tabelle ist weg" "$(echo "$ENTD" | grep -c '<table class=\"list\">')" "0"

# «Ich will UHD, notfalls 1080p» braucht kein zweites Profil.
PROFSEITE=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/profile")
check "Die Profilseite bietet den Rückfall an" \
      "$(echo "$PROFSEITE" | grep -c 'id=\"rf-bis\"')" "1"
# Was entsteht, soll dastehen, bevor es entsteht.
check "Mit einer Vorschau auf das Ergebnis" \
      "$(echo "$PROFSEITE" | grep -c 'id=\"rf-vorschau\"')" "1"
# Die Klasse hint gibt es im Stylesheet gar nicht - der Absatz stand ohne Stil da.
check "Kein Absatz mehr in einer Klasse ohne Stil" \
      "$(echo "$PROFSEITE" | grep -c 'class=\"hint\"')" "0"

# Wie viel ins Protokoll geht, gehoert in die Einstellungen und nicht in die
# Konfigurationsdatei: wer einen Fehler sucht, soll die Stufe drehen koennen,
# ohne auf den Server zu muessen.
# Versorgt, aber nicht fertig: eigener Zustand, eigene Seite. Ohne sie ist das
# Rueckfallprofil unsichtbar.
UNTER=$(curl -s -c $JAR -b $JAR "$BASE/unter-wunsch")
check "Die Seite «Unter Wunschqualität» steht" \
      "$(echo "$UNTER" | grep -c 'Unter Wunschqualität')" "4"
check "Und startet die Aufwertungssuche" \
      "$(echo "$UNTER" | grep -c 'aufgabe/SearchUpgrades')" "1"
check "Die Seitenleiste führt dorthin" \
      "$(echo "$UNTER" | grep -c '/unter-wunsch')" "1"
# Auf dieser Seite darf nichts geloescht werden: der Eintrag ist versorgt, das
# Einzige, was wegkann, ist der Wunsch nach etwas Besserem.
check "Kein Löschknopf auf der Aufwertungsseite" \
      "$(echo "$UNTER" | grep -c 'serieLoeschen(this)\|filmLoeschen(this)')" "0"
# Was vorliegt und was gewuenscht ist, gehoert in die Zeile: sonst muss man
# jeden Eintrag einzeln aufmachen, um zu entscheiden, ob es reicht.
check "Die vorhandene Stufe steht in der Zeile" \
      "$([ "$(echo "$UNTER" | grep -c 'class=\"stufen\"')" -gt 0 ] && echo ja)" "ja"
check "Und das Profil daneben" \
      "$([ "$(echo "$UNTER" | grep -c 'stufen__profil')" -gt 0 ] && echo ja)" "ja"

# Die Sicherheitsseite trägt zusammen, was Foyer über die Verschlüsselung
# seiner Wege weiss - einschliesslich dessen, was der Download-Client über
# seine eigenen Newsserver sagt.
# Sichtbar sind sechzig Zeilen. Nach einer langen Fehlersuche steht da lauter
# Vergangenheit, und das Neue findet man nicht mehr.
check "Das Protokoll lässt sich leeren" \
      "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'protokollLeeren(this)')" "1"
VORHER=$(mysql -N foyer -e "SELECT COUNT(*) FROM app_log" 2>/dev/null)
curl -s -o /dev/null -c $JAR -b $JAR -X POST \
     -H "X-CSRF-Token: $(grep foyer_csrf $JAR | awk '{print $7}')" \
     "$BASE/system/protokoll/leeren"
NACHHER=$(mysql -N foyer -e "SELECT COUNT(*) FROM app_log" 2>/dev/null)
check "Danach ist es leer" "$([ "$NACHHER" -lt "$VORHER" ] && echo ja)" "ja"
# Ein Protokoll, das ohne Erklärung leer ist, wirft beim nächsten Blick genau
# die Frage auf, die es beantworten soll.
check "Bis auf die Zeile, dass geleert wurde" \
      "$(mysql -N foyer -e "SELECT COUNT(*) FROM app_log WHERE message LIKE 'Protokoll geleert%'" 2>/dev/null)" "1"

# Formate und die Wartezeit: beide Mechanismen gab es im Schema laengst, nur
# einstellen liess sich keiner.
# «Lädt» allein sagt nichts darüber, ob es zwei Minuten oder zwei Stunden
# dauert. Die Zahlen kommen aus dem Abgleich, der ohnehin jede Minute läuft -
# keine zusätzliche Anfrage bei NZBGet.
# Wer einen Eintrag pausiert, nimmt ihn aus der Suche — und damit aus der Liste.
# Er verschwand dann vollständig: keine Datei, kein Eintrag, kein Hinweis. Man
# sah nur, dass nichts passiert, und fand nirgends heraus warum.
mysql foyer -e "UPDATE media_item SET monitored = 0
                 WHERE id = (SELECT item_id FROM media_unit u
                              WHERE NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)
                              LIMIT 1)" 2>/dev/null
PAUSE=$(curl -s -c $JAR -b $JAR "$BASE/fehlt")
check "Pausierte Einträge werden gemeldet" \
      "$([ "$(echo "$PAUSE" | grep -cE 'pausiert')" -ge 1 ] && echo ja)" "ja"
check "Und lassen sich ansehen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/fehlt?pausiert=1" | grep -c 'Pausierte Einträge')" "1"
check "Dort steht ein Weg zurück in die Suche" \
      "$([ "$(curl -s -c $JAR -b $JAR "$BASE/fehlt?pausiert=1" | grep -c 'Fortsetzen')" -ge 1 ] && echo ja)" "ja"
mysql foyer -e "UPDATE media_item SET monitored = 1" 2>/dev/null

# Schalter hatten gar keinen Außenabstand: sie klebten aneinander und am
# Feldraster darüber. Zwischen einem Eingabefeld und einem Schalter gehört mehr
# Luft als zwischen zwei Schaltern — das eine ist ein Themenwechsel, das andere
# eine Aufzählung.
check "Schalter halten Abstand" \
      "$(grep -c '^\.switch { margin-top' public/assets/app.css)" "1"
check "Und mehr davon nach einem Feldraster" \
      "$(grep -c '^\.felder + \.switch,' public/assets/app.css)" "1"

# Eine Tabelle mit kurzen Werten zieht die Spalten sonst über die ganze Breite
# auseinander: zwischen «0» und «05.09.2026 15:41» klaffen dann zehn Zentimeter
# Nichts, und die Zahlen stehen dort, wo niemand sie sucht.
check "Die Tabellen halten ihre Spalten zusammen" \
      "$(grep -rc '<table class="list">' templates/ 2>/dev/null | grep -v ':0$' | wc -l)" "0"
# Die Tabelle wird so breit wie ihr Inhalt, statt sich über die volle Breite zu
# strecken: dann stehen die Spalten von selbst beieinander.
check "Und die Regel dazu steht im Stylesheet" \
      "$(grep -c 'list--eng { width: auto' public/assets/app.css)" "1"

# Drei Abschnitte auf einer Seite, in der Reihenfolge, in der man hinsieht: was
# sich gerade bewegt, was darauf wartet, was vorbei ist. Vorher waren das drei
# Menuepunkte fuer eine Geschichte, und man sprang zwischen ihnen hin und her.
auftrag_anlegen
mysql foyer -e "INSERT INTO history (item_id, event_type, source_title, quality_id)
                SELECT id, 'download_folder_imported', 'Ein.Film.2024.German.DL', 21
                  FROM media_item LIMIT 1" 2>/dev/null
DREI=$(curl -s -c $JAR -b $JAR "$BASE/fehlt")
check "In Bearbeitung zeigt, was läuft" \
      "$([ "$(echo "$DREI" | grep -c 'Läuft gerade')" -ge 1 ] && echo ja)" "ja"
check "Und was ansteht" \
      "$([ "$(echo "$DREI" | grep -c 'Steht an')" -ge 1 ] && echo ja)" "ja"
check "Und was erledigt ist" \
      "$([ "$(echo "$DREI" | grep -c 'Erledigt')" -ge 1 ] && echo ja)" "ja"
check "Mit einem Weg zum ganzen Verlauf" \
      "$([ "$(echo "$DREI" | grep -c 'alles ansehen')" -ge 1 ] && echo ja)" "ja"
# Die alten Seiten bleiben erreichbar — für Lesezeichen und den Weg «alles
# ansehen» —, nur aus der Navigation sind sie raus.
check "Die Navigation führt nicht mehr zur Warteschlange" \
      "$(echo "$DREI" | grep -c 'rail__link" href="/warteschlange"')" "0"
check "Die Seite selbst antwortet weiter" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR "$BASE/warteschlange")" "200"
# «tafel» ist eine Karte mit Innenabstand, kein Zeilenbehälter: die Zeilen
# gehören in «rows», sonst quetscht sich alles in die halbe Breite.
check "Die Abschnitte nutzen den Zeilenbehälter" \
      "$([ "$(echo "$DREI" | grep -c 'class="rows rows--bearbeitung"')" -ge 3 ] && echo ja)" "ja"
# Alle Zeilen tragen dieselben Spalten, auch leere: sonst wandern die Zahlen
# beim Scrollen hin und her, je nachdem was in der Zeile steht.
check "Und alle Zeilen dieselben Spalten" \
      "$(echo "$DREI" | grep -c 'row__meta')" \
      "$(echo "$DREI" | grep -c 'row__state')"
# Der Ladestand gehört an den Rand, wo am Telefon der Daumen liegt und der Blick
# beim Durchscrollen hängenbleibt: eine Zahl, darunter der Zustand in einem Wort.
check "Handy: der Ladestand steht in Prozent da" \
      "$([ "$(curl -s -c $HJAR -b $HJAR "$BASE/fehlt" | grep -cE 'class="stand"')" -ge 1 ] && echo ja)" "ja"
# Warteschlange und Verlauf stehen jetzt auf «In Bearbeitung» — auch am Telefon.
check "Handy: die Mehr-Seite führt nicht mehr zur Warteschlange" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/mehr" | grep -c '>Warteschlange<')" "0"
check "Handy: dort ebenfalls drei Abschnitte" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/fehlt" | grep -cE 'Läuft gerade|Erledigt')" "2"
auftrag_weg

# Ein gescheiterter Auftrag ist eine Quittung, keine Aufgabe: das Release ist
# gesperrt, die Suche nach Ersatz laeuft, der Verlauf hat es festgehalten. Ohne
# den Satz sieht es aus, als warte hier etwas auf einen Handgriff.
auftrag_anlegen
mysql foyer -e "UPDATE queue_item SET status = 'failed',
                       status_message = 'Die Reparatur ist gescheitert.'
                 WHERE download_id = 'ui-test'" 2>/dev/null
QUITTUNG=$(curl -s -c $JAR -b $JAR "$BASE/warteschlange")
check "Ein gescheiterter Auftrag erklärt sich" \
      "$(echo "$QUITTUNG" | grep -c 'Release gesperrt, es wird nach Ersatz gesucht')" "1"
check "Und lässt sich gesammelt entfernen" \
      "$([ "$(echo "$QUITTUNG" | grep -cE '[0-9]+ Gescheiterte entfernen')" -ge 1 ] && echo ja)" "ja"
curl -s -o /dev/null -c $JAR -b $JAR -X POST \
     -H "X-CSRF-Token: $(grep foyer_csrf $JAR | awk '{print $7}')" \
     "$BASE/warteschlange-aufraeumen"
check "Danach ist die Liste leer" \
      "$(mysql -N foyer -e "SELECT COUNT(*) FROM queue_item WHERE status = 'failed'" 2>/dev/null)" "0"

# Ob der Client steht, liest die Warteschlange seit 0.8.30 aus dem, was der
# Downloadabgleich gemerkt hat; sie fragt nicht mehr selbst und wartet nicht.
mysql foyer -e "INSERT INTO config (name, value)
                SELECT CONCAT('client_zustand_', id), '{\"pausiert\":true,\"grund\":\"von Hand angehalten\"}'
                  FROM download_client WHERE name = 'Testclient'
                    ON DUPLICATE KEY UPDATE value = VALUES(value)" 2>/dev/null
check "Ein pausierter Client steht über der Warteschlange" \
      "$(curl -s -c $JAR -b $JAR "$BASE/warteschlange" | grep -c 'Testclient steht:</strong> von Hand angehalten')" "1"
mysql foyer -e "DELETE FROM config WHERE name LIKE 'client_zustand_%'" 2>/dev/null
check "Läuft er, steht dort nichts" \
      "$(curl -s -c $JAR -b $JAR "$BASE/warteschlange" | grep -c 'steht:</strong>')" "0"

auftrag_anlegen
mysql foyer -e "UPDATE queue_item SET size = 68100000000, size_left = 25878000000,
                       status = 'downloading' WHERE download_id = 'ui-test'" 2>/dev/null
FEHLT=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/fehlt")")
check "Die Bearbeitungsliste zeigt den Fortschritt" \
      "$([ "$(echo "$FEHLT" | grep -c 'mark--downloading')" -ge 1 ] && echo ja)" "ja"
check "Mit Prozentzahl und Größe" \
      "$([ "$(echo "$FEHLT" | grep -cE '[0-9]+ %')" -ge 1 ] && echo ja)" "ja"
# Am Telefon steht der Prozentsatz jetzt am Rand statt im Fliesstext, und die
# Größe daneben als «geladen / gesamt» — dieselbe Sprache wie am Rechner.
check "Handy: dort ebenfalls" \
      "$([ "$(curl -s -c $HJAR -b $HJAR "$BASE/fehlt" | grep -cE 'class="stand"|GB / ')" -ge 1 ] && echo ja)" "ja"
auftrag_weg

# Die Fusszeile eines Treffers darf umbrechen: der Chip «im Bestand» schob den
# Knopf auf schmalen Telefonen sonst aus dem sichtbaren Bereich, und dort war
# er nicht weg, sondern nur nicht zu sehen.
check "Die Trefferzeile bricht um" \
      "$(grep -A3 'treffer__fuss {' public/assets/app.css | grep -c 'flex-wrap: wrap')" "1"
check "Und nur der Indexername schrumpft" \
      "$(grep -c 'treffer__fuss .btn { flex: 0 0 auto' public/assets/app.css)" "1"

FORM=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/formate")
check "Die Formatseite steht" "$(echo "$FORM" | grep -c 'name=\"begriffe\"')" "1"
check "Der Reiter führt dorthin" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/profile" | grep -c 'einstellungen/formate')" "1"
check "Die Wartezeit lässt sich einstellen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/profile" | grep -c 'name=\"usenet_delay\"')" "1"
check "Und das Profil kennt eine Untergrenze" \
      "$([ "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/profile" | grep -c 'name=\"min_format_score\"')" -ge 1 ] && echo ja)" "ja"

SICH=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/sicherheit")
check "Die Sicherheitsseite steht" \
      "$(echo "$SICH" | grep -c 'einstellungen/sicherheit')" "1"
# Bis 0.8.20 stand dort, auch der CSRF-Keks trage «httponly». Er trägt es nicht.
check "Sie sagt über die Kekse, was gesetzt wird" \
      "$(echo "$SICH" | grep -c 'Sitzung und CSRF zusätzlich') $(echo "$SICH" | grep -c 'der Sitzungskeks zusätzlich «httponly»')" "0 1"
check "Und nennt die Strecken einzeln" \
      "$([ "$(echo "$SICH" | grep -c 'class=\"eyebrow\"')" -ge 3 ] && echo ja)" "ja"
check "Der Reiter steht in der Unternavigation" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/darstellung" | grep -c 'einstellungen/sicherheit')" "1"

# Zwölf Dateien derselben Serie ergaben zwölf Kacheln und eine Scrollleiste -
# die Reihe zeigte, was zuletzt geschrieben wurde, nicht was dazukam.
UEBER=$(curl -s -c $JAR -b $JAR "$BASE/")
check "Die Übersicht zeigt höchstens elf Kacheln" \
      "$([ "$(echo "$UEBER" | grep -c 'class=\"card\"')" -le 11 ] && echo ja)" "ja"
check "Und fasst Serien zu einer zusammen" \
      "$([ "$(echo "$UEBER" | grep -cE '[0-9]+ Folgen')" -ge 1 ] && echo ja)" "ja"

ALLG=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/allgemein")
check "Die Protokollstufe lässt sich einstellen" \
      "$(echo "$ALLG" | grep -c 'name=\"log_level\"')" "1"
check "Mit allen drei Stufen" \
      "$(echo "$ALLG" | grep -cE 'value=\"(betrieb|ausfuehrlich|debug)\"')" "3"
# Und daneben soll stehen, welche gerade gilt - sonst sucht man nach Zeilen,
# die gar nicht geschrieben werden.
check "Die Systemseite nennt die geltende Stufe" \
      "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'Stufe <strong>')" "1"
check "Ein Rückfallprofil entsteht" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
         -d '{"cutoff_quality_id":21,"min_quality_id":14}' \
         "$BASE/einstellungen/profile/rueckfall" | grep -c 'angelegt')" "1"
# Die untere Stufe muss unter der Wunschqualität liegen, sonst ist es keiner.
check "Verkehrt herum wird abgewiesen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         -H 'Content-Type: application/json' -d '{"cutoff_quality_id":14,"min_quality_id":21}' \
         "$BASE/einstellungen/profile/rueckfall")" "422"
mysql foyer -e "DELETE FROM quality_profile WHERE name LIKE '%notfalls%';"

check "Handy: Entdecken lässt die Qualität wählen" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/entdecken?q=test" | grep -c 'profilstreifen')" "1"

# Die Ansicht lässt sich festhalten, sonst stellte sie sich am Schreibtisch
# beim ersten Laden selbst zurück.
check "Eine feste Ansicht wird nicht überschrieben" \
      "$(vorlage templates/handy/base.twig | grep -c "endsWith('-fest')")" "1"
check "Und sie lässt sich in den Einstellungen wählen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/darstellung" \
         | grep -oE 'type="button" data-ansicht' | wc -l)" "3"
# Die alte Debug-Seite ist entfernt.
# Das Protokoll ist der längste Block der Systemseite und steht am Ende. Wer
# sie öffnet, will meist zu den Aufgaben darüber. Seit 0.8.29 ebenso
# eingeklappt: «Zuletzt gelaufen», die gesperrten Releases und die
# Sicherungen. Ein erledigter Auftrag und ein gesperrtes Release sorgen
# dafür, dass die ersten beiden auch etwas zeigen.
mysql foyer -e "
    INSERT INTO command (name, status, started_at, ended_at, message)
    VALUES ('Housekeeping', 'completed', NOW(), NOW(), 'UI-Test');
    INSERT INTO blocklist (source_title, message) VALUES ('Gesperrt.im.UI.Test.2026.1080p-GRP', 'UI-Test');"
SYS=$(curl -s -c $JAR -b $JAR "$BASE/system")
check "Fünf Blöcke sind einklappbar" \
      "$(grep -c '<details class=\"protokoll\">' templates/settings/system.twig)" "5"
check "Zuletzt gelaufen ist eingeklappt" \
      "$(echo "$SYS" | grep -A8 '>Zuletzt gelaufen<' | grep -c '<details class=\"protokoll\">')" "1"
check "Gesperrte Releases ebenso" \
      "$(echo "$SYS" | grep -B3 -E '<span>[0-9]+ gesperrt</span>' | grep -c '<details class=\"protokoll\">')" "1"
check "Und nicht offen" "$(echo "$SYS" | grep -c 'protokoll\" open')" "0"
# Was drinsteckt, sagt die Überschrift; man muss nicht aufklappen, um zu
# sehen, ob etwas schiefging.
check "Die Überschrift zählt die Aufträge" \
      "$(echo "$SYS" | grep -cE '<span>[0-9]+ (Auftrag|Aufträge)</span>')" "1"
mysql foyer -e "DELETE FROM blocklist WHERE source_title = 'Gesperrt.im.UI.Test.2026.1080p-GRP'"
# Ohne Zahl in der Überschrift müsste man aufklappen, um zu wissen, ob es sich
# lohnt.
check "Die Überschrift nennt die Zeilenzahl" \
      "$(echo "$SYS" | grep -cE '[0-9]+ Zeilen?<')" "1"

check "Der Metadatenbericht ist weg" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
         "$BASE/system/metadatenbericht")" "404"

check "Handy: wo ein Bild kommt, wird es eingeblendet" \
      "$(echo "$HDET" | grep -c 'class=\"kachel__bild kachel__bild--erwartet\"')" "1"
# Nirgends mehr ein Anfangsbuchstabe — auch nicht im Kalender, der seine
# Kacheln im Skript baut.
for SEITE in "/bestand" "/kalender" "/antraege" "/fehlt"; do
    check "Handy: kein Buchstabe auf $SEITE" \
          "$(curl -s -c $HJAR -b $HJAR "$BASE$SEITE" | grep -c 'kachel__leer')" "0"
done
check "Auch nicht mehr im Stylesheet" \
      "$(curl -s "$BASE/assets/app.css" | grep -c 'kachel__leer\|besetzung__initialen')" "0"

# Die Seiten unter «Mehr» haben jetzt eigene Handyfassungen — vorher lag dort
# die Seitenleiste quer über dem Inhalt.
for SEITE in "/entdecken" "/antraege" "/warteschlange" "/verlauf" "/ueber"; do
    EIG=$(curl -s -c $HJAR -b $HJAR "$BASE$SEITE")
    check "Handy: $SEITE hat eine eigene Fassung" \
          "$(echo "$EIG" | grep -c 'handy-rueckfall')" "0"
    check "Handy: $SEITE ohne Seitenleiste" "$(echo "$EIG" | grep -c 'class=\"rail\"')" "0"
    check "Handy: $SEITE mit Leiste unten" "$(echo "$EIG" | grep -c 'class=\"tabbar\"')" "1"
done

# Sieben Tage Zwischenspeicher ohne Versionsangabe hiessen: jede Änderung am
# Aussehen blieb für wiederkehrende Besucher eine Woche unsichtbar.
check "Das Stylesheet trägt die Programmversion" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'app.css?v=')" "1"
check "Auf der Anmeldeseite auch" \
      "$(curl -s "$BASE/login" | grep -c 'app.css?v=')" "1"

# Nur wo Text gelesen werden muss, bleibt es beim Gerüst.
for SEITE in "/system" "/einstellungen/allgemein"; do
    RUE=$(curl -s -c $HJAR -b $HJAR "$BASE$SEITE")
    check "Handy: $SEITE bekommt ein brauchbares Gerüst" \
          "$(echo "$RUE" | grep -c 'handy-rueckfall')" "1"
    check "Handy: und die Leiste unten" "$(echo "$RUE" | grep -c 'class=\"tabbar\"')" "1"
done
# Am Schreibtisch ändert sich dadurch nichts.
check "Schreibtisch: kein Rückfall-Gerüst" \
      "$(curl -s -c $JAR -b $JAR "$BASE/system" | grep -c 'handy-rueckfall')" "0"
# Die Seitenleiste bleibt im Markup, wird aber ausgeblendet — sie zu entfernen
# hiesse, jede Vorlage anzufassen.
check "Die Seitenleiste wird ausgeblendet" \
      "$(curl -s "$BASE/assets/app.css" | grep -c 'body.handy-rueckfall .rail { display: none; }')" "1"
# Einmal einlesen, bevor irgendeine Pruefung sie braucht.
WC=$(cat public/web.config)

check "Das F des Logos wird ausgeliefert" "$(code $JAR '/assets/f-mark.webp')" "200"
# Die PNG-Fassungen fuer dunklen Grund waren pixelgleich mit den WebP-Dateien
# und von keiner Seite verwendet; sie sind mit 0.8.12 entfallen.
check "Keine doppelten PNG-Logos mehr" \
      "$([ -f public/assets/logo.png ] || [ -f public/assets/f-mark.png ] && echo da || echo weg)" "weg"
check "Die Logo-Varianten laden erst bei Bedarf" \
      "$(grep -h 'logo--' templates/base.twig templates/login.twig templates/bare.twig | grep '<img' | grep -vc 'loading="lazy"')" "0"
check "Auch für hellen Grund" "$(code $JAR '/assets/f-mark-light.png')" "200"
# IIS liefert nur aus, was er kennt — ohne MIME-Zuordnung antwortet er mit 404.
check "Die web.config kennt .webp" "$(echo "$WC" | grep -c 'mimeType="image/webp"')" "1"

# Die Inhaltsrichtlinie verbietet eval. Alpine wertete jeden Ausdruck über
# new Function aus und blieb unter IIS stumm: «Läuft gerade» zeigte nie etwas,
# die Pille in der Kopfleiste stand leer da.
check "Die Inhaltsrichtlinie verbietet eval" "$(echo "$WC" | grep -c 'unsafe-eval')" "0"
check "Der Testserver schickt sie ebenfalls" \
      "$(curl -s -D - -o /dev/null -b $JAR "$BASE/" | grep -ci '^content-security-policy:')" "1"
check "Kein Baustein braucht eval" "$(grep -rlE 'x-data|x-init|x-text|x-for' templates | wc -l)" "0"
check "Alpine ist entfernt" "$([ -f public/assets/alpine.min.js ] && echo da || echo weg)" "weg"
UEB2=$(curl -s -c $JAR -b $JAR "$BASE/")
check "Die Übersicht hat ihre Aktivitätsanzeige" "$(echo "$UEB2" | grep -c 'id="aktivitaet"')" "1"
check "Die Kopfleiste zählt mit" "$(echo "$UEB2" | grep -c 'id="aktiv"')" "1"
check "Beide aus einer Abfrage" "$(echo "$UEB2" | grep -c 'api/activity')" "1"

# Fremdtext in einem JS-Zeichenketten-Literal innerhalb eines HTML-Attributs:
# Twig maskiert den Apostroph zu &#039;, und der HTML-Parser macht ihn wieder
# zum Apostroph — BEVOR JavaScript den Text sieht. Damit bricht ein Name aus
# der Zeichenkette aus. json_encode erzeugt stattdessen ein vollständiges
# Literal in doppelten Anführungszeichen.
mysql foyer -e "INSERT INTO indexer (name, implementation, enable_rss, enable_auto_search,
                enable_interactive_search, priority, settings)
                VALUES (CONCAT('Boese x', CHAR(39), '); alert(1); //'), 'newznab', 1, 1, 1, 25, '{}');"
IDXH=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/indexer")
check "Ein Name kann nicht aus dem Skript ausbrechen" \
      "$(echo "$IDXH" | grep -cF 'Indexer x&#039;); alert')" "0"
check "Er steht als eigenes Literal da" \
      "$(echo "$IDXH" | grep -c 'Indexer . + &quot;Boese')" "1"
mysql foyer -e "DELETE FROM indexer WHERE name LIKE 'Boese%';"

# «..» kam durch die Pfadprüfung der Bildweiterreichung: der Pfad landet in
# einer Adresse an den Plex-Server, samt Merkmal.
check "Die Bildweiterreichung weist Pfadausbrüche ab" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR \
         "$BASE/plex-bild?pfad=s%3A%2F..%2F..%2Fconfig%2Fconfig.php")" "400"
# Und alles, was kein Bild ist: bis 0.8.10 reichte sie jeden Pfad mit dem
# Merkmal des Besitzers an Plex weiter, auch für Antragsteller.
for api in s%3A%2Faccounts s%3A%2Fstatus%2Fsessions s%3A%2F%3A%2Fprefs s%3A%2Flibrary%2Fsections; do
    check "Keine Plex-Schnittstelle über den Bildweg ($api)" \
          "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ "$BASE/plex-bild?pfad=$api")" "400"
done
check "Ein Bildpfad geht weiter an Plex" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR \
         "$BASE/plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F1%2Fthumb%2F1790038563")" "502"

# Zwei Fassungen derselben Anmeldeseite waren nach zwei Versionen bereits
# auseinandergelaufen.
check "Die Anmeldeseite gibt es nur einmal" \
      "$([ -f templates/handy/login.twig ] && echo mehrfach || echo einmal)" "einmal"
check "Und sie zeigt das Logo auf beiden Wegen" \
      "$(curl -s -H 'User-Agent: Mozilla/5.0 (Linux; Android 15)' "$BASE/login" \
         | grep -c 'class=\"login__logo\"')" "1"
check "Und .webmanifest" "$(echo "$WC" | grep -c 'application/manifest+json')" "1"
# Auf hellem Grund braucht das Logo seine eigene Fassung — Schriftzug und F.
check "Das Logo hat eine helle Fassung" \
      "$([ "$(echo "$VOR" | grep -c 'logo-light.png')" -ge 1 ] && echo ja)" "ja"
check "Das F ebenfalls" \
      "$([ "$(echo "$VOR" | grep -c 'f-mark-light.png')" -ge 1 ] && echo ja)" "ja"

# Mit autofocus im Markup klappte der Browser seine Kennwortverwaltung sofort
# auf und legte sie über das Logo.
check "Das Anmeldefeld wird nicht sofort scharfgestellt" \
      "$(echo "$VOR" | grep -cE '<input[^>]* autofocus')" "0"
# Scharfgestellt wird per Skript, und nur mit Maus: am Telefon schöbe die
# Tastatur alles weg.
check "Sondern per Skript, und nur am Schreibtisch" \
      "$(echo "$VOR" | grep -c "matchMedia('(pointer: fine)')")" "1"

# Was am Schreibtisch dazukam, muss auch am Telefon ankommen. Jede dieser
# Zeilen stand einmal nur in der einen Fassung - und fiel erst auf, als jemand
# am Telefon danach suchte.
HMEHR=$(curl -s -c $HJAR -b $HJAR "$BASE/mehr")
check "Handy: der Weg zur Aufwertungsseite" \
      "$(echo "$HMEHR" | grep -c '/unter-wunsch')" "1"

HWQ=$(curl -s -c $HJAR -b $HJAR "$BASE/unter-wunsch")
check "Handy: dort lässt sich behalten" \
      "$([ "$(echo "$HWQ" | grep -c 'aufwertungAus')" -ge 1 ] && echo ja)" "ja"
check "Handy: und nichts gelöscht" \
      "$(echo "$HWQ" | grep -c 'serieLoeschen\|filmLoeschen')" "0"

# Ohne Termin zeichnet der Kalender kein Gitter - und dann steht auch das
# Skript nicht auf der Seite, das die Verweise baut.
mysql foyer -e "INSERT INTO upcoming_release
    (tmdb_id, release_type, release_date, title, original_title, overview, poster_path, popularity)
    VALUES (999001, 3, DATE_ADD(CURDATE(), INTERVAL 3 DAY), 'Testtermin', 'Testtermin',
            'Nur für den Test.', '/t.jpg', 1)" 2>/dev/null
check "Handy: der Kalender führt auf die Vorschau" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/kalender" | grep -c '/vorschau/')" "1"
check "Und am Schreibtisch ebenso" \
      "$(curl -s -c $JAR -b $JAR "$BASE/kalender" | grep -c '/vorschau/')" "1"
mysql foyer -e "DELETE FROM upcoming_release WHERE tmdb_id = 999001" 2>/dev/null

auftrag_anlegen
check "Handy: die Warteschlange kann abgleichen und importieren" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/warteschlange" | grep -c "aufgabe(this, '")" "2"
# Der Auftrag bleibt noch einen Augenblick liegen: die dritte Reihe auf der
# Startseite ist «Läuft gerade».
START=$(curl -s -c $HJAR -b $HJAR "$BASE/")
check "Handy: der Start hat ein Titelbild" "$(echo "$START" | grep -c 'class=\"held\"')" "1"
check "Handy: und waagerechte Reihen" "$(echo "$START" | grep -c 'reihe__band')" "3"
auftrag_weg

# Am Schreibtisch bleibt alles beim Alten.
check "Schreibtisch: Seitenleiste steht" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'class=\"rail\"')" "1"
check "Schreibtisch: keine Leiste unten" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'class=\"tabbar\"')" "0"

# Wo es keine eigene Fassung gibt, bleibt es bei der gewohnten — sie zu
# schrumpfen waere schlechter als sie zu lassen.
check "Handy: Einstellungen bleiben wie gehabt" \
      "$(curl -s -c $HJAR -b $HJAR "$BASE/einstellungen/allgemein" | grep -c 'class=\"rail\"')" "1"

check "Als App installierbar" "$(code $JAR '/manifest.webmanifest')" "200"

# --- Härtung fürs offene Netz ---------------------------------------------
# Foyer steht über eine Portfreigabe im Internet. Was hier fehlt, probiert ein
# Scanner innerhalb von Stunden durch.
for KOPF in "Content-Security-Policy" "X-Frame-Options" "X-Content-Type-Options" \
            "Referrer-Policy" "Permissions-Policy"; do
    check "Die Kopfzeile $KOPF wird gesetzt" \
          "$(echo "$WC" | grep -c "<add name=\"$KOPF\"")" "1"
done
# Fremde Skriptquellen bleiben ausgesperrt, auch wenn Inline erlaubt sein muss.
check "Fremde Skriptquellen sind ausgesperrt" \
      "$(echo "$WC" | grep -c "script-src 'self' 'unsafe-inline'")" "1"
check "Einbetten in fremde Seiten ist verboten" \
      "$(echo "$WC" | grep -c "frame-ancestors 'none'")" "1"

# Die Umleitung auf HTTPS muss VOR der Umschreibung stehen — sonst liefe die
# Anfrage erst durch index.php und die Umleitung käme zu spät.
check "Die Umleitung steht vor der Umschreibung" \
      "$(echo "$WC" | grep -n 'name=\"HTTPS erzwingen\"\|name=\"Foyer Front Controller\"' \
         | head -1 | grep -c 'HTTPS erzwingen')" "1"
# Ohne diese Ausnahme scheitert die Zertifikatserneuerung — lautlos, und erst
# nach sechzig Tagen.
check "Die Zertifikatsprüfung bleibt auf HTTP" \
      "$(echo "$WC" | grep -c 'input=\"{REQUEST_URI}\".*acme-challenge.*negate=\"true\"')" "1"
# Für die nackte IP und für Namen aus dem Heimnetz gibt es kein Zertifikat;
# eine Umleitung dorthin endete in einer Warnung.
check "Die nackte IP wird nicht umgeleitet" \
      "$(echo "$WC" | grep -c '\^\[0-9\.\]+(:\[0-9\]+)?\$')" "1"
check "Heimnetznamen ebenfalls nicht" \
      "$(echo "$WC" | grep -c 'fritz\\.box')" "1"

# HSTS gehört nach PHP: über HTTP ist es wirkungslos, und wer Foyer nur im
# Heimnetz betreibt, soll sich nicht aus Versehen aussperren.
check "HSTS kommt nicht über HTTP" \
      "$(curl -s -D - -o /dev/null -c $JAR -b $JAR "$BASE/" | grep -ci 'strict-transport')" "0"
check "HSTS kommt über HTTPS" \
      "$(curl -s -D - -o /dev/null -c $JAR -b $JAR -H 'X-Forwarded-Proto: https' "$BASE/" \
         | grep -ci 'strict-transport')" "1"

# Ein Konto liess sich nachträglich auf «1234» setzen — genau solche Kennwörter
# probiert ein Scanner zuerst.
# Ein eigenes Wegwerfkonto: der Kennwortwechsel beendet dessen Sitzungen, und
# ein späterer Test meldet sich sonst mit einer an, die es nicht mehr gibt.
mysql -e "DELETE FROM foyer.app_user WHERE username = 'haertungstest';
          INSERT INTO foyer.app_user (username, display_name, role, password_hash, created_at)
          VALUES ('haertungstest', 'Härtungstest', 'requester',
                  '\$2y\$12\$abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ012', NOW());"
UZWEI=$(mysql -N -e "SELECT id FROM foyer.app_user WHERE username = 'haertungstest'")
UNAME=haertungstest
VORHER=$(mysql -N -e "SELECT password_hash FROM foyer.app_user WHERE id=$UZWEI")
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
     -H 'Content-Type: application/json' \
     -d "{\"id\":$UZWEI,\"username\":\"$UNAME\",\"role\":\"requester\",\"password\":\"1234\"}" \
     "$BASE/einstellungen/benutzer"
check "Ein zu kurzes Kennwort wird nicht gesetzt" \
      "$(mysql -N -e "SELECT password_hash FROM foyer.app_user WHERE id=$UZWEI")" "$VORHER"

# Ein Kennwortwechsel, der die alten Sitzungen stehen lässt, ist wirkungslos
# gegen den Fall, für den man ihn macht.
mysql -e "INSERT INTO foyer.app_session (token, user_id, created_at, expires_at)
          VALUES (REPEAT('c',64), $UZWEI, NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY));"
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" \
     -H 'Content-Type: application/json' \
     -d "{\"id\":$UZWEI,\"username\":\"$UNAME\",\"role\":\"requester\",\"password\":\"einsehrlangeskennwort\"}" \
     "$BASE/einstellungen/benutzer"
check "Ein Kennwortwechsel beendet fremde Sitzungen" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_session WHERE user_id=$UZWEI")" "0"
check "Die eigene Sitzung überlebt ihn" "$(code $JAR '/')" "200"
mysql -e "DELETE FROM foyer.app_user WHERE username = 'haertungstest';"

# Die Staffelauswahl wird von beiden Ansichten eingebunden und ruft foyerAufgabe
# auf. Fehlte der Helfer in der Handyfassung, bräche «Aufnehmen» dort ab.
SERH=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' ORDER BY id LIMIT 1")
DETH=$(mitskripten "$(curl -s -c $HJAR -b $HJAR "$BASE/eintrag/$SERH")")
check "Handy: die Staffelauswahl ist vollständig" \
      "$(echo "$DETH" | grep -c 'function foyerAufgabe')" "1"
# Jede aufgerufene Adresse muss es auch geben.
check "Handy: das Pausieren trifft die richtige Adresse" \
      "$(echo "$DETH" | grep -c 'ueberwachen')" "1"
# Fünf Abfragen, die der Schreibtisch nie anzeigt, wären dort verschenkt.
check "Die Handydaten werden nur fürs Telefon geholt" \
      "$(grep -c 'handy ? \$this->fuerHandy()' ../foyer/src/Web/Controller/DashboardController.php 2>/dev/null \
         || grep -c 'handy ? \$this->fuerHandy()' src/Web/Controller/DashboardController.php)" "1"
rm -f $HJAR

check "Die Nachweisseite antwortet" "$(code $JAR '/ueber')" "200"
check "Sie trägt den geforderten Satz" \
      "$(echo "$UEB" | grep -c 'not endorsed or certified by TMDB')" "1"
check "Und das offizielle Logo" "$(echo "$UEB" | grep -c 'assets/tmdb.svg')" "1"
check "Das Logo wird auch ausgeliefert" "$(code $JAR '/assets/tmdb.svg')" "200"
# Es muss weniger prominent sein als das eigene Zeichen — 19 Pixel hoch gegen
# das Foyer-Zeichen in der Seitenleiste.
check "Es bleibt klein" "$(echo "$UEB" | grep -c 'height=\"19\"')" "1"
# Erreichbar über die Versionszeile: dort sucht man «Über».
check "Von jeder Seite erreichbar" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'rail__ueber')" "1"
# Und auf der Seite, die man zuerst sieht — die Versionszeile findet, wer
# sucht; hier stolpert man darüber.
check "Auch von der Übersicht aus" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'uebersicht__fuss')" "1"
# Und als Menüpunkt: die Versionszeile sieht nicht nach einem Verweis aus, und
# die Fußzeile steht ganz unten — beides zu versteckt für eine Pflichtangabe.
check "Und über die Seitenleiste" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c '#i-info')" "1"
check "Der Menüpunkt wird hervorgehoben" \
      "$(echo "$UEB" | grep -c 'ueber\" aria-current=\"page\"')" "1"
# Auch ein Antragsteller sieht ihn: die Nachweise gelten jedem, der die Daten
# zu sehen bekommt.
check "Ein Antragsteller sieht ihn ebenfalls" \
      "$(curl -s -c $JARJ -b $JARJ "$BASE/" | grep -c '#i-info')" "1"
# Genannt wird nur, was benutzt wird.
mysql -e "UPDATE foyer.config SET value='' WHERE name='omdb_api_key';"
check "Ohne OMDb-Schlüssel keine OMDb-Nennung" \
      "$(curl -s -c $JAR -b $JAR "$BASE/ueber" | grep -c 'omdbapi.com')" "0"
mysql -e "UPDATE foyer.config SET value='x' WHERE name='omdb_api_key';"
check "Mit Schlüssel schon" \
      "$(curl -s -c $JAR -b $JAR "$BASE/ueber" | grep -c 'omdbapi.com')" "1"
mysql -e "UPDATE foyer.config SET value='' WHERE name='omdb_api_key';"

check "Die Seitenleiste nennt In Bearbeitung" \
      "$(echo "$WANT" | grep -c 'rail__text">In Bearbeitung</span></a>')" "1"
check "Die Überschrift auch" "$(echo "$WANT" | grep -c '<h1>In Bearbeitung</h1>')" "1"
check "Der Seitentitel auch" "$(echo "$WANT" | grep -c '<title>In Bearbeitung')" "1"
check "«Fehlt noch» steht nirgends mehr" "$(echo "$WANT" | grep -c 'Fehlt noch')" "0"
check "Die Übersicht nennt die Kachel genauso" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c '>In Bearbeitung</div>')" "1"
# Der Zustandsmarker bleibt: eine Folge fehlt, sie ist nicht in Bearbeitung.
SERID2=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' ORDER BY id LIMIT 1")
check "Der Zustand einer Folge heisst weiter fehlt" \
      "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$SERID2" | grep -c 'mark--missing"></span>fehlt')" "1"
check "Die Adresse /fehlt gilt weiter" "$(code $JAR '/fehlt')" "200"

check "Die Seitenleiste nennt Filme & Serien" \
      "$(echo "$LIB" | grep -c 'rail__text">Filme &amp; Serien</span></a>')" "1"
check "Die Überschrift auch" \
      "$(echo "$LIB" | grep -c '<h1>Filme &amp; Serien</h1>')" "1"
check "Der Seitentitel auch" \
      "$(echo "$LIB" | grep -c '<title>Filme &amp; Serien')" "1"
check "Kein rohes Kaufmanns-Und im Titel" \
      "$(echo "$LIB" | grep -cE '<title>.*& ')" "0"
check "Das Wort «Bestand» steht nirgends mehr" \
      "$(echo "$LIB" | grep -c 'Bestand')" "0"
# Die Adresse bleibt: sie steht in Lesezeichen und in dreissig internen Verweisen.
check "Die Adresse /bestand gilt weiter" "$(code $JAR '/bestand')" "200"

check "Zeilenlisten sind Karten" \
      "$(echo "$CSSL" | grep -A 5 '^\.rows {' | grep -c 'border: 1px solid var(--line)')" "1"
check "Die letzte Zeile hat keinen Strich" \
      "$(echo "$CSSL" | grep -c '\.rows > \.row:last-child { border-bottom: 0; }')" "1"
check "Die Grundschrift ist enger gesetzt" \
      "$(echo "$CSSL" | grep -c 'font-size: 14px;')" "1"

check "Die Anmeldeseite trägt die Bänder" "$(echo "$LOGIN" | grep -c 'login__baender')" "1"
check "Sie sind für Vorleseprogramme unsichtbar" \
      "$(echo "$LOGIN" | grep -c 'class="baender login__baender" aria-hidden="true"')" "1"
check "Die Übersicht trägt sie auch" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'class="baender hero__baender" aria-hidden="true"')" "1"
CSSD=$(curl -s "$BASE/assets/app.css")
check "Die Bänder schwingen" "$(echo "$CSSD" | grep -c '@keyframes fy-wiegen-1')" "1"
check "Die Bänder haben Umriss und Verlauf" \
      "$(echo "$LOGIN" | grep -c 'id="fy-band-rand-oben"\|id="fy-band-unten"')" "2"
# Ohne die Rücklage fiele bei fehlendem color-mix die ganze Kurzschreibweise
# aus und der Kasten hätte gar keine Fläche.
check "Der Anmeldekasten hat eine Rücklage ohne color-mix" \
      "$(echo "$CSSD" | grep -A 8 '^\.login__box {' | grep -c 'background: var(--ink);')" "1"
check "Die Beschriftungen stehen kräftig" \
      "$(echo "$CSSD" | grep -c 'color: var(--text-strong); font-weight: 600')" "1"


check "Die Hover-Fläche ist in allen Themen gesetzt" \
      "$(curl -s "$BASE/assets/app.css" | grep -c -- '--ok-flaeche:')" "3"
check "Und wird von den Schaltflächen benutzt" \
      "$(curl -s "$BASE/assets/app.css" | grep -A 3 '^\.btn:hover {' | grep -c 'background: var(--ok-flaeche)')" "1"

# Der Bestand muss den Zulauf zeigen koennen, sonst waere ein Titel, dessen
# Download scheitert, nirgends auffindbar.
check "Die Liste kennt den Zulauf" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand" | grep -c 'type=zulauf')" "1"
check "Und die Ansicht antwortet" "$(code $JAR '/bestand?type=zulauf')" "200"

echo
echo "== 8a  Unmittelbar in die Bibliothek"

# Wer freigeben darf, soll sich nichts selbst genehmigen müssen. Katalog und
# Releasesuche stecken in einem Programm, also muss der Weg vom gefundenen
# Titel zum Release durchgehen.
TA=$(grep foyer_csrf $JAR | awk '{print $7}')
VORHER=$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")
ANTWORT=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TA" -H 'Content-Type: application/json' \
          -d '{"id":"777001","quelle":"tmdb","tmdb_id":777001,"media_type":"movie","title":"Prüffilm","year":2011}' \
          "$BASE/bestand/hinzufuegen")
NEUID=$(echo "$ANTWORT" | grep -oE '"item_id":[0-9]+' | cut -d: -f2)

check "Der Titel wird angelegt" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")" "$(( VORHER + 1 ))"
check "Mit Wurzelordner und Profil" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE id=$NEUID AND root_folder_id IS NOT NULL AND quality_profile_id IS NOT NULL")" "1"
check "Ein Film bekommt sofort seine Einheit" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_unit WHERE item_id=$NEUID")" "1"
check "Der Metadatenabgleich wird angestossen" \
      "$(mysql -N -e "SELECT body FROM foyer.command WHERE name='RefreshMetadata' AND status='queued' ORDER BY id DESC LIMIT 1")" \
      "{\"item_id\":$NEUID}"
check "Ohne Antrag" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE item_id=$NEUID")" "0"

# Ein zweiter Aufruf darf keinen zweiten Eintrag anlegen.
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TA" -H 'Content-Type: application/json' \
     -d '{"id":"777001","quelle":"tmdb","media_type":"movie","title":"Prüffilm","year":2011}' \
     "$BASE/bestand/hinzufuegen"
check "Ein zweites Mal legt nichts Neues an" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")" "$(( VORHER + 1 ))"

check "Von dort geht es zur Releasesuche" "$(code $JAR "/eintrag/$NEUID/releases")" "200"

# Aus Entdecken mit Kennung vom Indexer: sie landet am Eintrag, und derselbe
# Film unter anderem Releasenamen wird kein zweiter Eintrag.
VORHER=$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TA" -H 'Content-Type: application/json' \
     -d '{"media_type":"movie","title":"Der Wolkenfischer - Cloudburst","year":2007,"imdb_id":"0486655","tmdb_id":"2270"}' \
     "$BASE/bestand/hinzufuegen"
check "Entdecken: Kennungen vom Indexer am Eintrag" \
      "$(mysql -N -e "SELECT CONCAT(tmdb_id, ' ', imdb_id) FROM foyer.media_item WHERE title='Der Wolkenfischer - Cloudburst'")" "2270 tt0486655"
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TA" -H 'Content-Type: application/json' \
     -d '{"media_type":"movie","title":"Der Wolkenfischer","year":2007,"imdb_id":"tt0486655"}' \
     "$BASE/bestand/hinzufuegen"
check "… und derselbe Film unter anderem Namen wird kein zweiter Eintrag" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")" "$(( VORHER + 1 ))"
mysql -e "DELETE FROM foyer.media_item WHERE imdb_id='tt0486655'"
check "Ohne Titel kommt eine Fehlermeldung" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TA" \
         -H 'Content-Type: application/json' -d '{"media_type":"movie"}' "$BASE/bestand/hinzufuegen")" "422"
check "Ein Antragsteller darf das nicht" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ" \
         -H 'Content-Type: application/json' -d '{"title":"X","media_type":"movie"}' "$BASE/bestand/hinzufuegen")" "403"

echo
echo "== 8b  Zuordnen von Hand"

OHNE=$(mysql -N -e "SELECT id FROM foyer.media_item ORDER BY id LIMIT 1")
mysql -e "UPDATE foyer.media_item SET metadata_source=NULL, metadata_id=NULL WHERE id=$OHNE"

check "Die Liste kennt den Filter ohne Zuordnung" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand?type=offen" | grep -c 'ohne Zuordnung')" "1"
check "Und zeigt genau die offenen" \
      "$(curl -s -c $JAR -b $JAR "$BASE/bestand?type=offen" | grep -c '<tr')" \
      "$(( $(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE metadata_id IS NULL") + 1 ))"
check "Die Detailseite weist auf die Zuordnung hin" \
      "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$OHNE" | grep -c 'Von Hand zuordnen')" "1"
check "Die Zuordnungsmaske ist erreichbar" "$(code $JAR "/eintrag/$OHNE/zuordnen")" "200"
check "Antragsteller darf nicht zuordnen" "$(code $JARJ "/eintrag/$OHNE/zuordnen")" "403"

TZ=$(grep foyer_csrf $JAR | awk '{print $7}')
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" -H 'Content-Type: application/json' \
     -d '{"kennung":"99999","quelle":"tmdb"}' "$BASE/eintrag/$OHNE/zuordnen"
check "Die Auswahl wird übernommen" \
      "$(mysql -N -e "SELECT CONCAT(metadata_source,':',metadata_id) FROM foyer.media_item WHERE id=$OHNE")" "tmdb:99999"
# Die TMDB-Nummer kommt mit, die alten Querverweise gehen. Bis 0.8.10 blieb
# die alte Nummer stehen, und die Suche fragte den Indexer weiter mit ihr.
check "Die TMDB-Nummer kommt mit" \
      "$(mysql -N -e "SELECT tmdb_id FROM foyer.media_item WHERE id=$OHNE")" "99999"
check "Die alten Querverweise gehen" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE id=$OHNE AND imdb_id IS NULL AND tvdb_id IS NULL")" "1"
BELEGT=$(mysql -N -e "SELECT tmdb_id FROM foyer.media_item WHERE id<>$OHNE AND tmdb_id IS NOT NULL
                       AND media_type=(SELECT media_type FROM foyer.media_item WHERE id=$OHNE) LIMIT 1")
check "Eine vergebene TMDB-Nummer wird abgewiesen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" \
         -H 'Content-Type: application/json' -d "{\"kennung\":\"$BELEGT\",\"quelle\":\"tmdb\"}" \
         "$BASE/eintrag/$OHNE/zuordnen")" "409"
check "Eine unbekannte Quelle ebenso" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" \
         -H 'Content-Type: application/json' -d '{"kennung":"1","quelle":"erfunden"}' \
         "$BASE/eintrag/$OHNE/zuordnen")" "422"
# Nicht zählen, sondern vergleichen: verschachtelte Anführungszeichen in einem
# LIKE brechen in der Schale, und dann trifft das Muster alles.
# Auf diesen Eintrag prüfen, nicht auf den jüngsten Auftrag: seit «Angaben
# auffrischen» ebenfalls einen Metadatenabgleich einreiht, kann der jüngste zu
# einem ganz anderen Eintrag gehören.
check "Der Abgleich wird angestossen" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.command
                       WHERE name='RefreshMetadata' AND status='queued'
                         AND JSON_EXTRACT(body, '\$.item_id') = $OHNE")" "1"
check "Ohne Auswahl kommt eine Fehlermeldung" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" \
         -H 'Content-Type: application/json' -d '{}' "$BASE/eintrag/$OHNE/zuordnen")" "422"

# Die Oberfläche muss auf den Auftrag warten können, sonst zeigt die
# Detailseite den alten Stand und man lädt selbst neu, bis sich etwas tut.
AUFTRAG=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" -H 'Content-Type: application/json' \
          -d '{"kennung":"12345","quelle":"tmdb"}' "$BASE/eintrag/$OHNE/zuordnen" \
          | grep -oE '"auftrag":[0-9]+' | cut -d: -f2)
check "Die Zuordnung nennt die Auftragsnummer" "$([ -n "$AUFTRAG" ] && echo ja || echo nein)" "ja"
check "Der Stand des Auftrags ist abrufbar" \
      "$(curl -s -c $JAR -b $JAR "$BASE/api/auftrag/$AUFTRAG" | grep -c '\"status\"')" "1"
check "Er gilt zunächst als nicht fertig" \
      "$(curl -s -c $JAR -b $JAR "$BASE/api/auftrag/$AUFTRAG" | grep -c '\"fertig\":false')" "1"
check "Ein unbekannter Auftrag ergibt 404" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR "$BASE/api/auftrag/999999")" "404"

mysql -e "UPDATE foyer.command SET status='completed', progress=100 WHERE id=$AUFTRAG"
check "Nach dem Abschluss gilt er als fertig" \
      "$(curl -s -c $JAR -b $JAR "$BASE/api/auftrag/$AUFTRAG" | grep -c '\"fertig\":true')" "1"

curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TZ" "$BASE/eintrag/$OHNE/zuordnung-loesen"
check "Die Zuordnung lässt sich aufheben" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE id=$OHNE AND metadata_id IS NULL")" "1"

echo
echo "== 9  Assistent"
# Der Assistent gehoert zur Installation: offen, solange die Einrichtung nicht
# abgeschlossen ist. Seine letzte Seite schliesst ihn; hier wird er dazwischen
# wieder geoeffnet, damit die Schritte danach noch pruefbar sind.
OFFEN="DELETE FROM foyer.config WHERE name = 'einrichtung_abgeschlossen'"
mysql -e "$OFFEN"
for pfad in /assistent /assistent/indexer /assistent/client /assistent/fertig; do
    check "GET $pfad" "$(code $JAR "$pfad")" "200"
done
check "Die letzte Seite schließt ihn" \
      "$(mysql -N -e "SELECT value FROM foyer.config WHERE name = 'einrichtung_abgeschlossen'")" "1"
mysql -e "$OFFEN"
check "Verwalter kommt nicht an den Assistenten" "$(code $JARA /assistent)" "403"

TW=$(grep foyer_csrf $JAR | awk '{print $7}')
befund=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TW" -H 'Content-Type: application/json' \
  -d '{"url":"nicht-mal-eine-adresse","api_key":"x"}' "$BASE/assistent/indexer/pruefen")
check "Diagnose antwortet mit einem Befund" "$(echo "$befund" | grep -c '\"stufen\"')" "1"
check "Eine kaputte Adresse gilt als nicht gelungen" "$(echo "$befund" | grep -c '\"gelungen\":false')" "1"

curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TW" -H 'Content-Type: application/json' \
  -d '{"name":"Assistentenindexer","url":"https://beispiel.test","api_key":"abc","priority":"25"}' \
  "$BASE/assistent/indexer/speichern"
check "Der Assistent legt den Indexer an" \
  "$(mysql -N -e "SELECT COUNT(*) FROM foyer.indexer WHERE name='Assistentenindexer'")" "1"

check "Ein doppelter Name wird abgefangen" \
  "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TW" \
     -H 'Content-Type: application/json' -d '{"name":"Assistentenindexer","url":"https://x.test","api_key":"y"}' \
     "$BASE/assistent/indexer/speichern")" "409"

# Danach ist er zu: kein Menüeintrag, Aufrufe führen zur Übersicht.
code $JAR /assistent/fertig > /dev/null
check "Nach der Einrichtung: /assistent führt zur Übersicht" \
      "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c $JAR -b $JAR "$BASE/assistent")" "302 $BASE/"
check "… auch die Schritte darin" "$(code $JAR /assistent/indexer)" "302"
check "… und Speichern wird abgelehnt" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TW" \
         -H 'Content-Type: application/json' -d '{"name":"Nachzuegler","url":"https://x.test","api_key":"y"}' \
         "$BASE/assistent/indexer/speichern")" "409"
check "Kein Assistent im Menü" "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'assistent')" "0"
check "Handy: kein Assistent unter «Mehr»" "$(curl -s -c $HJAR -b $HJAR "$BASE/mehr" | grep -c 'assistent')" "0"
check "Einstellungen verweisen nicht mehr auf ihn" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/indexer" "$BASE/einstellungen/clients" | grep -c 'assistent')" "0"

echo
echo "== 9b  Navigation einklappen"
START=$(curl -s -c $JAR -b $JAR "$BASE/")
check "Die Navigation hat einen Knopf zum Einklappen" "$(echo "$START" | grep -c 'class="rail__klappe"')" "1"
check "Ausgeklappt ist der Anfang" "$(echo "$START" | grep -c 'class="leiste-zu"')" "0"
check "Der Knopf sagt, dass sie offen ist" "$(echo "$START" | grep -c 'aria-expanded="true"')" "1"
check "Eingeklappt erscheinen die Namen als Hinweis" "$(echo "$START" | grep -c 'id="rail-tip"')" "1"
check "Das F liegt über dem Schriftzug" "$(echo "$START" | grep -c 'assets/f-mark.webp')" "2"
check "Ohne Merkmal wird nichts gemerkt" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H 'Content-Type: application/json' \
         -d '{"eingeklappt":true}' "$BASE/einstellungen/leiste")" "403"
check "Einklappen wird am Konto gemerkt" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
         -d '{"eingeklappt":true}' "$BASE/einstellungen/leiste")" '{"eingeklappt":true}'
ZU=$(curl -s -c $JAR -b $JAR "$BASE/bestand")
# Die Klasse steht schon im Markup: setzte sie erst ein Skript, klappte die
# Leiste bei jedem Seitenwechsel sichtbar zusammen.
check "Die nächste Seite kommt eingeklappt" "$(echo "$ZU" | grep -c 'class="leiste-zu"')" "1"
check "Und der Knopf sagt es" "$(echo "$ZU" | grep -c 'aria-expanded="false"')" "1"
check "Die Darstellung zeigt die Wahl" \
      "$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/darstellung" | grep -c 'name="leiste_eingeklappt" value="1" checked')" "1"
# Wer unter Darstellung speichert, ohne das Feld anzufassen, behält den Stand.
curl -s -o /dev/null -c $JAR -b $JAR -X POST "$BASE/einstellungen/darstellung" \
     -d "_token=$TOKEN&theme=auto&banner=1&view=list&leiste_eingeklappt=1"
check "Speichern unter Darstellung behält sie" \
      "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'class="leiste-zu"')" "1"
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
     -d '{"eingeklappt":false}' "$BASE/einstellungen/leiste"
check "Und wieder ausgeklappt" "$(curl -s -c $JAR -b $JAR "$BASE/" | grep -c 'class="leiste-zu"')" "0"
check "Andere Konten bleiben unberührt" "$(curl -s -c $JARJ -b $JARJ "$BASE/" | grep -c 'class="leiste-zu"')" "0"

echo
echo "== 9b  Rollen, Telefon, Anträge und Löschen (0.8.12)"

# «In Bearbeitung» und «Unter Wunschqualität» nur für Verwalter, wie es die
# Seitenleiste schon immer zeigte. Am Telefon stand der Weg dorthin für alle in
# der unteren Leiste, und die Seiten selbst fragten nach keiner Rolle.
check "Antragsteller: «In Bearbeitung» bleibt zu" "$(code $JARJ /fehlt)" "403"
check "Ebenso «Unter Wunschqualität»" "$(code $JARJ /unter-wunsch)" "403"
check "Der Verwalter sieht beide" "$(code $JARA /fehlt) $(code $JARA /unter-wunsch)" "200 200"
check "Warteschlange und Verlauf ebenso nicht" "$(code $JARJ /warteschlange) $(code $JARJ /verlauf)" "403 403"
check "Die Aktivität verrät ihm keine Releasenamen" "$(body $JARJ /api/activity)" '{"commands":[],"queue":[]}'
check "Und die Übersicht zeigt ihm keinen leeren Aktivitätsblock" "$(body $JARJ / | grep -c 'id="aktivitaet"')" "0"
check "Der Verwalter behält alles" "$(code $JARA /warteschlange) $(code $JARA /verlauf) $(body $JARA / | grep -c 'id="aktivitaet"')" "200 200 1"
AHJAR=/tmp/jar-admin-handy.txt
cp $JAR $AHJAR
printf '127.0.0.1\tFALSE\t/\tFALSE\t0\tfoyer_ansicht\thandy\n' >> $AHJAR
JHJAR=/tmp/jar-bruno-handy.txt
cp $JARJ $JHJAR
printf '127.0.0.1\tFALSE\t/\tFALSE\t0\tfoyer_ansicht\thandy\n' >> $JHJAR
JSTART=$(curl -s -c $JHJAR -b $JHJAR "$BASE/")
check "Am Telefon steht für ihn unten kein «Bearbeitung»" "$(echo "$JSTART" | grep -c '#i-gap"/></svg>Bearbeitung')" "0"
check "Sondern «Anträge»" "$(echo "$JSTART" | grep -c '#i-inbox"/></svg>Anträge')" "1"
check "Die Übersicht am Telefon führt ihn nicht in die Warteschlange" \
      "$(echo "$JSTART" | grep -c 'href="/warteschlange"')" "0"
check "Unter «Mehr» fehlt «Unter Wunschqualität»" \
      "$(curl -s -c $JHJAR -b $JHJAR "$BASE/mehr" | grep -c '/unter-wunsch')" "0"
check "Der Verwalter behält «Bearbeitung»" \
      "$(curl -s -c $AHJAR -b $AHJAR "$BASE/" | grep -c '#i-gap"/></svg>Bearbeitung')" "1"

# Am Telefon fehlte das Poster der Detailseite immer: die Vorlage las eine
# Variable, die niemand setzte. Ebenso der Fortschrittsbalken der Warteschlange.
PFILM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='movie' AND images LIKE '%poster%' ORDER BY id LIMIT 1")
check "Am Telefon zeigt die Detailseite das Poster" \
      "$(curl -s -c $AHJAR -b $AHJAR "$BASE/eintrag/$PFILM" | grep -c 'class="dtl__poster"')" "1"
QK=$(mysql -N -e "INSERT INTO foyer.download_client (name, implementation, enabled, priority, settings)
    VALUES ('UI-Probe', 'sabnzbd', 1, 9, '{\"host\":\"127.0.0.1\",\"port\":9,\"api_key\":\"x\"}');
    SELECT LAST_INSERT_ID();")
mysql -e "INSERT INTO foyer.queue_item (item_id, download_client_id, download_id, title, status, size, size_left, quality_id)
          VALUES ($PFILM, $QK, 'probe-balken', 'Balken.Probe.2160p', 'downloading', 1000, 250, 0)"
check "Am Telefon zeigt die Warteschlange den Fortschritt" \
      "$(curl -s -c $AHJAR -b $AHJAR "$BASE/warteschlange" | grep -c 'class="balken"><i style="width:75%"')" "1"
mysql -e "DELETE FROM foyer.queue_item WHERE download_id='probe-balken'"

# Der Verlauf am Telefon kannte die Ereignisse nur unter Namen, die nie
# geschrieben werden, und zeigte die rohen Bezeichner.
mysql -e "INSERT INTO foyer.history (item_id, event_type, source_title) VALUES ($PFILM, 'download_folder_imported', 'Verlauf.Probe.2160p')"
HVERLAUF=$(curl -s -c $AHJAR -b $AHJAR "$BASE/verlauf")
check "Am Telefon heißt ein Import «übernommen»" "$([ "$(echo "$HVERLAUF" | grep -c 'übernommen')" -ge 1 ] && echo ja)" "ja"
check "Und kein roher Bezeichner steht da" "$(echo "$HVERLAUF" | grep -c 'download_folder_imported')" "0"
mysql -e "DELETE FROM foyer.history WHERE source_title='Verlauf.Probe.2160p'"

# Ein vorgemerkter Film trägt sein Datum an der Einheit und stand damit ein
# zweites Mal im Kalender, als «Folge» unter dem Filter «Serien».
KFILM=$(mysql -N -e "INSERT INTO foyer.media_item (media_type,title,sort_title,clean_title,quality_profile_id,monitored)
    VALUES ('movie','Kalenderprobe','kalenderprobe','kalenderprobe',(SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1),1);
    SELECT LAST_INSERT_ID();")
mysql -e "INSERT INTO foyer.media_unit (item_id, monitored, air_date) VALUES ($KFILM, 1, CURDATE() + INTERVAL 3 DAY)"
check "Ein Film mit Termin steht nicht als Folge im Kalender" \
      "$(curl -s -c $JAR -b $JAR "$BASE/kalender" | grep -c 'Kalenderprobe')" "0"
mysql -e "DELETE FROM foyer.media_item WHERE id = $KFILM"

# Ein Suchbegriff mit «&» zerbrach die Links zum Umschalten und Blättern.
check "Ein Suchbegriff mit «&» bleibt in den Links heil" \
      "$([ "$(curl -s -c $JAR -b $JAR "$BASE/bestand?q=Tom%26Jerry" | grep -o 'q=Tom%26Jerry' | wc -l)" -ge 2 ] && echo ja)" "ja"
check "Blättern behält den Schalter der Seite" \
      "$(grep -c "'blaettern' => \$this->urlBase . '/unter-wunsch?'" src/Web/Controller/LibraryController.php) $(grep -c 'blatt.leiste(pager, blaettern)' templates/wanted.twig) $(grep -c '{{ blaettern }}seite=' templates/handy/wanted.twig)" "1 1 2"

# «Staffeln ändern» bei einer Serie ohne Folgenliste endete in einem
# Skriptfehler: die Auswahl war nur im Zweig mit Folgen eingebunden.
LEER=$(mysql -N -e "INSERT INTO foyer.media_item (media_type,title,sort_title,clean_title,quality_profile_id,monitored)
    VALUES ('series','Folgenlos','folgenlos','folgenlos',(SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1),1);
    SELECT LAST_INSERT_ID();")
LSEITE=$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/eintrag/$LEER")")
check "Eine Serie ohne Folgen hat «Staffeln ändern»" "$(echo "$LSEITE" | grep -c 'Staffeln ändern</button>')" "1"
check "Und die Auswahl dahinter" "$(echo "$LSEITE" | grep -c 'async function staffelnHolen')" "1"
mysql -e "DELETE FROM foyer.media_item WHERE id = $LEER"

# Was ein Antragsteller schickt, wird geprüft, bevor es in die Tabelle geht.
TJ3=$(grep foyer_csrf $JARJ | awk '{print $7}')
check "Eine unbekannte Art gibt 422 statt einer Fehlerseite" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ3" -H 'Content-Type: application/json' \
         -d '{"media_type":"quatsch","title":"Irgendwas"}' "$BASE/antraege")" "422"
LANGTITEL=$(printf 'L%.0s' $(seq 1 600))
check "Ein überlanger Titel wird angenommen" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JARJ -b $JARJ -X POST -H "X-CSRF-Token: $TJ3" -H 'Content-Type: application/json' \
         -d "{\"media_type\":\"movie\",\"title\":\"$LANGTITEL\",\"poster\":\"https://zaehlpixel.example/p.gif\"}" "$BASE/antraege")" "201"
check "Gekürzt auf das, was die Spalte fasst" \
      "$(mysql -N -e "SELECT CHAR_LENGTH(title) FROM foyer.request WHERE title LIKE 'LLLL%'")" "512"
check "Eine fremde Bildadresse wird nicht gespeichert" \
      "$(mysql -N -e "SELECT COALESCE(poster_path, 'leer') FROM foyer.request WHERE title LIKE 'LLLL%'")" "leer"
RLANG=$(mysql -N -e "SELECT id FROM foyer.request WHERE title LIKE 'LLLL%'")
check "Entschieden wird einmal" \
      "$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" "$BASE/antrag/$RLANG/ablehnen" | grep -c declined)" "1"
check "Ein zweites Mal gibt 409" \
      "$(curl -s -o /dev/null -w '%{http_code}' -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" "$BASE/antrag/$RLANG/freigeben")" "409"
check "Und legt keinen Eintrag an" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item WHERE title LIKE 'LLLL%'")" "0"
mysql -e "DELETE FROM foyer.request WHERE id = $RLANG"

# Ein Profilwechsel sucht auch nach Besserem für das, was schon da ist.
mysql -e "DELETE FROM foyer.command WHERE name IN ('SearchWanted','SearchUpgrades') AND status='queued'"
NPROFIL=$(mysql -N -e "SELECT id FROM foyer.quality_profile ORDER BY id DESC LIMIT 1")
curl -s -o /dev/null -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
     -d "{\"profile_id\":$NPROFIL}" "$BASE/eintrag/$PFILM/profil"
check "Ein Profilwechsel sucht auch nach Besserem" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.command WHERE name='SearchUpgrades' AND status='queued' AND body LIKE '%\"item_id\":$PFILM%'")" "1"
mysql -e "DELETE FROM foyer.command WHERE name IN ('SearchWanted','SearchUpgrades') AND status='queued'"

# Ein Film lose im Wurzelordner: sein Ordner ist der Wurzelordner. Löschen
# mit Dateien räumte dann jeden leeren Ordner der Bibliothek weg, zuletzt den
# Wurzelordner selbst. Und der Download beim Client lief weiter.
WURZEL=$(mysql -N -e "SELECT path FROM foyer.root_folder WHERE media_type IN ('movie','both') ORDER BY id LIMIT 1")
mkdir -p "$WURZEL/leer-probe"
echo x > "$WURZEL/Lose.Probe.2020.mkv"
LOSE=$(mysql -N -e "INSERT INTO foyer.media_item (media_type,title,sort_title,clean_title,year,quality_profile_id,monitored,path)
    VALUES ('movie','Loseprobe','loseprobe','loseprobe',2020,(SELECT id FROM foyer.quality_profile ORDER BY id LIMIT 1),1,'$WURZEL');
    SELECT LAST_INSERT_ID();")
mysql -e "INSERT INTO foyer.media_file (item_id, relative_path, size, quality_id) VALUES ($LOSE, 'Lose.Probe.2020.mkv', 2, 0);
          INSERT INTO foyer.queue_item (item_id, download_client_id, download_id, title, status, quality_id)
          VALUES ($LOSE, $QK, 'probe-lose', 'Lose.Probe.2020.2160p', 'downloading', 0);"
ANTWORT=$(curl -s -c $JAR -b $JAR -X POST -H "X-CSRF-Token: $TOKEN" -H 'Content-Type: application/json' \
          -d '{"dateien":"1"}' "$BASE/eintrag/$LOSE/loeschen")
check "Der lose Film ist samt Datei gelöscht" "$(echo "$ANTWORT" | grep -c '"dateien_geloescht":1')" "1"
check "Die Datei ist weg" "$([ -f "$WURZEL/Lose.Probe.2020.mkv" ] && echo da || echo weg)" "weg"
check "Der Wurzelordner steht noch" "$([ -d "$WURZEL" ] && echo da || echo weg)" "da"
check "Und ein leerer Ordner darin auch" "$([ -d "$WURZEL/leer-probe" ] && echo da || echo weg)" "da"
check "Der Auftrag wurde beim Client abgemeldet" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_log WHERE message LIKE '%Lose.Probe.2020.2160p%UI-Probe%'")" "1"
check "Und aus der Warteschlange genommen" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.queue_item WHERE download_id='probe-lose'")" "0"
rmdir "$WURZEL/leer-probe"
mysql -e "DELETE FROM foyer.download_client WHERE id = $QK"

# Die Helfer für Anfragen standen in beiden Gerüsten und waren auseinander-
# gelaufen: nur die Fassung am Telefon fing einen Verbindungsabbruch ab.
check "Die Anfragehelfer stehen am Schreibtisch einmal" \
      "$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/")" | grep -c 'async function foyerPost')" "1"
check "Am Telefon ebenso" "$(mitskripten "$(curl -s -c $AHJAR -b $AHJAR "$BASE/")" | grep -c 'async function foyerPost')" "1"
check "Und beide fangen einen Verbindungsabbruch ab" \
      "$(mitskripten "$(curl -s -c $JAR -b $JAR "$BASE/")" | grep -c 'Keine Verbindung zum Server.')" "1"
check "Jedes Symbol im Vorrat wird benutzt" \
      "$(for s in $(grep -o '<symbol id="[^"]*"' templates/_icons.twig | sed 's/<symbol id="//;s/"//'); do
             grep -rq "#$s\"" templates || echo "$s"; done | wc -l)" "0"
# Filmabruf und Reihe, seit 0.8.14 auch die Darstellerseite und der Weg
# über den Namen: wen TMDB nicht kennt, der ist keine Störung.
check "Eine unbekannte TMDB-Kennung legt keine Pause ein" \
      "$(grep -c 'catch (\\App\\Metadata\\EintragUnbekannt)' src/Web/Controller/LibraryController.php)" "4"
check "Die Vorschau-Werkzeuge sind entfernt" \
      "$([ -f tests/build_preview.py ] || [ -f tests/fetch_pages.sh ] && echo da || echo weg)" "weg"
check "Und der Updater räumt sie auf bestehenden Installationen weg" \
      "$(grep -cE "'tests/(build_preview.py|fetch_pages.sh)'" src/Setup/Updater.php)" "2"

echo
echo "== 9c  Was nur der Server wissen soll (0.8.19)"

# Die Adresse einer NZB trägt den Schlüssel des Indexers. Bis 0.8.18 stand sie
# im Quelltext der Trefferliste und kam beim Holen aus der Anfrage zurück.
# Jetzt liegt sie auf dem Server, und der Browser kennt nur eine Kennung.
TP=$(grep foyer_csrf $JAR | awk '{print $7}')
sende() { # $1 Keksdatei, $2 Merkmal, $3 Pfad, $4 Rumpf -> Statuscode
    curl -s -o /tmp/ui-antwort.txt -w '%{http_code}' -c "$1" -b "$1" -X POST \
         -H "X-CSRF-Token: $2" -H 'Content-Type: application/json' -d "$4" "$BASE$3"
}
KENN=0123456789abcdef0123456789abcdef
FILM=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='movie' ORDER BY id LIMIT 1")
mysql foyer -e "DELETE FROM release_angebot;
    INSERT INTO release_angebot (kennung, indexer_id, titel, download, guid)
    VALUES ('$KENN', 0, 'Ein.Angebot.2021.1080p.WEB-DL-GRP', 'https://indexer.test/nzb/1?apikey=GEHEIM', 'guid-angebot')"
VORHER=$(mysql -N -e "SELECT COUNT(*) FROM foyer.command WHERE name='GrabRelease'")

check "Holen ohne Kennung wird abgewiesen" "$(sende $JAR $TP "/eintrag/$FILM/release-holen" '{}')" "422"
check "Eine Adresse aus der Anfrage zählt nicht mehr" \
      "$(sende $JAR $TP "/eintrag/$FILM/release-holen" '{"titel":"X.2021.1080p","download":"http://127.0.0.1/geheim","indexer":1}')" "422"
check "Eine erfundene Kennung ebenso wenig" \
      "$(sende $JAR $TP "/eintrag/$FILM/release-holen" '{"angebot":"ffffffffffffffffffffffffffffffff"}')" "410"
check "Bis dahin wurde nichts eingereiht" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.command WHERE name='GrabRelease'")" "$VORHER"
check "Mit der Kennung wird eingereiht" \
      "$(sende $JAR $TP "/eintrag/$FILM/release-holen" "{\"angebot\":\"$KENN\"}")" "202"
check "Und zwar mit Name und Adresse vom Server" \
      "$(mysql -N -e "SELECT CONCAT(JSON_VALUE(body, '$.titel'), ' ', JSON_VALUE(body, '$.download'), ' ', JSON_VALUE(body, '$.guid'))
                        FROM foyer.command WHERE name='GrabRelease' ORDER BY id DESC LIMIT 1")" \
      "Ein.Angebot.2021.1080p.WEB-DL-GRP https://indexer.test/nzb/1?apikey=GEHEIM guid-angebot"
mysql foyer -e "DELETE FROM command WHERE name='GrabRelease' AND status='queued'"

EINTRAEGE=$(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")
check "Aufnehmen mit erfundener Kennung legt nichts an" \
      "$(sende $JAR $TP /bestand/hinzufuegen '{"media_type":"movie","title":"Erfundenes Angebot","year":2021,"angebot":"ffffffffffffffffffffffffffffffff"}') $(mysql -N -e "SELECT COUNT(*) FROM foyer.media_item")" \
      "410 $EINTRAEGE"
check "Ein Antragsteller holt gar nichts" \
      "$(sende $JARJ $TJ "/eintrag/$FILM/release-holen" "{\"angebot\":\"$KENN\"}")" "403"
mysql foyer -e "DELETE FROM release_angebot"

# Aufträge tragen Releasenamen und Fehlermeldungen mit Pfaden. Über die
# laufende Nummer konnte sie bisher jeder Angemeldete der Reihe nach abfragen.
PROBE=$(mysql -N -e "INSERT INTO foyer.command (name, status, message) VALUES ('Housekeeping', 'completed', 'Geheimer.Releasename.2026'); SELECT LAST_INSERT_ID()")
check "Antragsteller: kein Blick in fremde Aufträge" "$(code $JARJ "/api/auftrag/$PROBE")" "403"
check "Der Verwalter darf weiter warten" "$(code $JARA "/api/auftrag/$PROBE")" "200"
mysql foyer -e "DELETE FROM command WHERE id = $PROBE"

# Eine erfundene Riesenzahl als TMDB-Nummer endete am INSERT, als Fehlerseite.
check "Ein Antrag mit erfundener Riesenzahl ist kein Serverfehler" \
      "$(sende $JARJ $TJ /antraege '{"media_type":"movie","title":"Riesenzahl","year":2020,"tmdb_id":"99999999999999999999","tvdb_id":"-7"}' | grep -c '^5')" "0"
check "Die Zahl wird dabei verworfen, nicht gekappt" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.request WHERE title='Riesenzahl' AND (tmdb_id IS NOT NULL OR tvdb_id IS NOT NULL)")" "0"
mysql foyer -e "DELETE r FROM request r WHERE r.title='Riesenzahl'; DELETE FROM media_item WHERE title='Riesenzahl'"
check "Eine Reihe mit unsinnigen Nummern ebenso wenig" \
      "$(sende $JAR $TP /reihe/aufnehmen '{"tmdb_ids":["-5","99999999999999999999","abc"]}')" "422"

# Doppelte Namen endeten am eindeutigen Schlüssel der Tabelle, als Fehlerseite.
OBEN=$(mysql -N -e "SELECT quality_id FROM foyer.quality_definition ORDER BY \`rank\` DESC LIMIT 1")
UNTEN=$(mysql -N -e "SELECT quality_id FROM foyer.quality_definition ORDER BY \`rank\` DESC LIMIT 1 OFFSET 3")
check "Ein Rückfallprofil lässt sich anlegen" \
      "$(sende $JAR $TP /einstellungen/profile/rueckfall "{\"cutoff_quality_id\":$OBEN,\"min_quality_id\":$UNTEN}")" "201"
check "Dasselbe ein zweites Mal ist ein Hinweis, kein Serverfehler" \
      "$(sende $JAR $TP /einstellungen/profile/rueckfall "{\"cutoff_quality_id\":$OBEN,\"min_quality_id\":$UNTEN}")" "409"
mysql foyer -e "DELETE FROM quality_profile WHERE name LIKE '%, notfalls %' AND id NOT IN (SELECT quality_profile_id FROM media_item)"
check "Ein Format ohne Namen: die Seite sagt, was fehlt" \
      "$(curl -s -L -c $JAR -b $JAR -d "_token=$TP&name=&begriffe=" "$BASE/einstellungen/formate" | grep -c 'Ein Format braucht einen Namen')" "1"
curl -s -o /dev/null -c $JAR -b $JAR -X POST -d "_token=$TP&name=Doppelt&begriffe=remux" "$BASE/einstellungen/formate"
check "Ein Format gleichen Namens: Hinweis statt Fehlerseite" \
      "$(curl -s -L -c $JAR -b $JAR -d "_token=$TP&name=Doppelt&begriffe=web" "$BASE/einstellungen/formate" | grep -c 'Ein Format mit dem Namen Doppelt gibt es schon')" "1"
mysql foyer -e "DELETE FROM custom_format WHERE name='Doppelt'"
check "Ein Konto gleichen Namens: die Meldung nennt den Namen" \
      "$(curl -s -L -c $JAR -b $JAR -d "_token=$TP&username=bruno&password=einsehrlangespw&role=requester" "$BASE/einstellungen/benutzer" | grep -c 'Den Namen bruno gibt es hier schon')" "1"
WURZEL=$(mysql -N -e "SELECT path FROM foyer.root_folder ORDER BY id LIMIT 1")
check "Ein Wurzelordner ein zweites Mal: Hinweis statt Fehlerseite" \
      "$(curl -s -L -c $JAR -b $JAR --data-urlencode "_token=$TP" --data-urlencode "path=$WURZEL/" "$BASE/einstellungen/wurzelordner" | grep -c 'gibt es hier schon')" "1"

echo
echo "== 9d  Fehlerseiten, Telefon und Kleinigkeiten (0.8.19)"

# Die Fehlerseite aus dem Front-Controller bekam bisher weder Rolle noch
# Darstellung noch Handygerüst mit.
F404=$(curl -s -c $JAR -b $JAR "$BASE/gibtsnicht")
check "404 am Schreibtisch: die Navigation kennt die Rolle" "$(echo "$F404" | grep -c 'href="/system"')" "1"
check "Und das Merkmal gegen fremde Seiten ist gesetzt" \
      "$(echo "$F404" | grep -cE 'name="csrf-token" content="[0-9a-f]{64}"')" "1"
H404=$(curl -s -c $AHJAR -b $AHJAR "$BASE/gibtsnicht")
check "404 am Telefon: im Gerüst der Handyansicht" \
      "$(echo "$H404" | grep -c '<body class="handy">') $(echo "$H404" | grep -c 'class="rail"')" "1 0"
check "Mit der Meldung und dem Weg zurück" \
      "$(echo "$H404" | grep -c 'Diese Seite gibt es nicht.') $(echo "$H404" | grep -c 'Zurück zur Übersicht')" "1 1"
check "Der Statuscode bleibt 404" "$(code $AHJAR /gibtsnicht)" "404"
check "Ein unbekannter Eintrag am Telefon ebenso" \
      "$(curl -s -c $AHJAR -b $AHJAR "$BASE/eintrag/999999" | grep -c '<body class="handy">')" "1"
check "Ohne Anmeldung bleibt es bei der schlichten Seite" \
      "$(curl -s "$BASE/gibtsnicht" | grep -c '<body class="bare">')" "1"

# Am Telefon ist der Titel in der Kopfzeile die Überschrift der Seite; «Mehr»
# und «In Bearbeitung» zeigten ihn darunter ein zweites Mal.
for SEITE in "/mehr" "/fehlt" "/bestand" "/kalender"; do
    check "Handy $SEITE: genau eine Überschrift" \
          "$(curl -s -c $AHJAR -b $AHJAR "$BASE$SEITE" | grep -o '<h1' | wc -l | tr -d ' ')" "1"
done
SERIE=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='series' AND status IN ('ended','continuing') ORDER BY id LIMIT 1")
if [ -n "$SERIE" ]; then
    HS=$(curl -s -c $AHJAR -b $AHJAR "$BASE/eintrag/$SERIE")
    check "Handy: der Stand einer Serie steht auf Deutsch da" \
          "$(echo "$HS" | grep -cE '<span>(ended|continuing)</span>') $(echo "$HS" | grep -cE '<span>(beendet|läuft)</span>')" "0 1"
fi

# Dasselbe Formular steht je Indexer, je Client und je Profil einmal auf der
# Seite; alle Namensfelder trugen dieselbe Kennung.
check "Die Formularfelder tragen eindeutige Kennungen" \
      "$(grep -c 'zusatz = eintrag.id' templates/settings/indexers.twig) $(grep -c "zusatz = client.id|default('neu')" templates/settings/_client_form.twig) $(grep -c "zusatz = profil.id|default('neu')" templates/settings/_profile_form.twig)" \
      "8 10 1"
PROFILSEITE=$(curl -s -c $JAR -b $JAR "$BASE/einstellungen/profile")
check "Auf der Profilseite kommt keine Kennung doppelt vor" \
      "$(echo "$PROFILSEITE" | grep -oE ' id="[^"]+"' | sort | uniq -d | wc -l | tr -d ' ')" "0"

# Die Übersicht nannte laufende Aufgaben beim internen Namen und den Zustand
# auf Englisch: «RefreshMetadata … queued».
AKT=$(mysql -N -e "INSERT INTO foyer.command (name, status) VALUES ('RefreshMetadata', 'queued'); SELECT LAST_INSERT_ID()")
check "Die Aktivität nennt Aufgaben beim Klarnamen" \
      "$(body $JARA /api/activity | grep -c '\"titel\":\"Metadaten auffrischen\"')" "1"
check "Und die Übersicht zeigt ihn samt Zustand in Worten" \
      "$(vorlage templates/dashboard.twig | grep -c 'c.titel || c.name') $(vorlage templates/dashboard.twig | grep -c "started: 'läuft'") $(vorlage templates/dashboard.twig | grep -c 'woerter\[c.status\]')" "1 1 1"
mysql foyer -e "DELETE FROM command WHERE id = $AKT"

# Der Grund der letzten Suche steht als eigene Zeile über die ganze Breite.
check "In Bearbeitung: der Grund hat seine eigene Zeile" \
      "$(curl -s -c $JARA -b $JARA "$BASE/fehlt" | grep -c 'class="row__grund sub--grund"' | awk '{print ($1 > 0) ? "ja" : "nein"}')" "ja"
check "Die Regel dazu steht im Stylesheet" \
      "$(grep -c '^\.row__grund {' public/assets/app.css) $(grep -c '^\.rows--bearbeitung \.row { flex-wrap: wrap' public/assets/app.css)" "1 1"
check "Und der Kopf der Übersicht schneidet am Fensterrand ab" \
      "$(grep -c 'overflow-x: clip;' public/assets/app.css)" "1"

echo
echo "== 9e  Zuletzt hinzugekommen (0.8.40)"
# Anlass: eine ganze Serie auf einmal eingelesen, und die Reihe auf der
# Übersicht zeigte nur noch diese eine Serie. Gelesen wurden die 120 jüngsten
# DATEIEN und erst danach je Titel gefaltet; 150 Folgen füllen die 120 allein.
TITELZAHL=$(mysql -N foyer -e "SELECT COUNT(DISTINCT item_id) FROM media_file")
mysql foyer -e "DELETE FROM media_item WHERE title = 'Stapelprobe';
    INSERT INTO media_item (media_type, title, sort_title, clean_title, year,
                            quality_profile_id, root_folder_id, monitored, added_at)
    VALUES ('series', 'Stapelprobe', 'stapelprobe', 'stapelprobe', 2021, 1, 1, 1, NOW());"
STAP=$(mysql -N foyer -e "SELECT id FROM media_item WHERE title = 'Stapelprobe'")
# Foyer schreibt Ortszeit, NOW() der Datenbank ist hier UTC: also an den
# jüngsten vorhandenen Zeitpunkt anschließen, nicht an NOW().
NEUESTE=$(mysql -N foyer -e "SELECT MAX(added_at) + INTERVAL 1 MINUTE FROM media_file")
mysql foyer -e "INSERT INTO media_file (item_id, relative_path, quality_id, added_at)
    SELECT $STAP, CONCAT('Stapelprobe/Folge ', seq, '.mkv'), 1, '$NEUESTE' FROM seq_1_to_150;"
REIHE=$(curl -s -c $JAR -b $JAR "$BASE/" | sed -n '/>Zuletzt hinzugekommen</,$p')
ERWARTET=$(( TITELZAHL + 1 > 11 ? 11 : TITELZAHL + 1 ))
check "Es gibt außer der Probe noch andere Titel mit Dateien" "$([ "$TITELZAHL" -ge 1 ] && echo ja)" "ja"
check "150 Folgen auf einmal verdrängen die anderen Titel nicht" \
      "$(echo "$REIHE" | grep -c '<a class=\"card\"')" "$ERWARTET"
check "Die Serie steht vorn, mit allen 150 Folgen" \
      "$(echo "$REIHE" | grep -m1 -A8 '<a class=\"card\"' | grep -oE 'Stapelprobe|150 Folgen' | sort -u | tr '\n' ' ')" "150 Folgen Stapelprobe "
mysql foyer -e "DELETE FROM media_file WHERE item_id = $STAP; DELETE FROM media_item WHERE id = $STAP;"

# Telefon und Fernseher (0.8.45): auch dort zählt die jüngste Datei, nicht wann
# der Titel aufgenommen wurde. Anlass: ein Film, Wochen vorher vorgemerkt, Datei
# heute, stand weit hinten; ein eben vorgemerkter Titel ohne Datei stand vorn.
mysql foyer -e "DELETE FROM media_item WHERE title IN ('Altprobe', 'Neuprobe');
    INSERT INTO media_item (media_type, title, sort_title, clean_title, year,
                            quality_profile_id, root_folder_id, monitored, added_at) VALUES
    ('movie', 'Altprobe', 'altprobe', 'altprobe', 2026, 1, 1, 1, NOW() - INTERVAL 30 DAY),
    ('movie', 'Neuprobe', 'neuprobe', 'neuprobe', 2027, 1, 1, 1, NOW() + INTERVAL 2 HOUR);"
ALT=$(mysql -N foyer -e "SELECT id FROM media_item WHERE title = 'Altprobe'")
NEU=$(mysql -N foyer -e "SELECT id FROM media_item WHERE title = 'Neuprobe'")
NEUESTE=$(mysql -N foyer -e "SELECT MAX(added_at) + INTERVAL 1 MINUTE FROM media_file")
mysql foyer -e "INSERT INTO media_file (item_id, relative_path, quality_id, added_at) VALUES ($ALT, 'Altprobe.mkv', 1, '$NEUESTE')"
HANDYZUL=$(curl -s -A 'Mozilla/5.0 (Linux; Android 15)' -c $JAR -b $JAR "$BASE/" | sed -n '/<h2>Zuletzt hinzugekommen</,/<\/section>/p')
check "Telefon: der Titel mit der jüngsten Datei steht vorn" \
      "$(echo "$HANDYZUL" | grep -m1 -oE 'kachel__titel">[^<]+' | sed 's/.*">//')" "Altprobe"
check "Telefon: ein Titel ohne Datei steht nicht in der Reihe" "$(echo "$HANDYZUL" | grep -c 'Neuprobe')" "0"
mysql foyer -e "DELETE FROM media_file WHERE item_id = $ALT; DELETE FROM media_item WHERE id IN ($ALT, $NEU);"

echo "== 9f  Demnächst im Programm (0.8.41)"
# Bis 0.8.40 «Heute im Programm»: nur gestern bis morgen, fast immer leer.
# Jetzt alles Vorgemerkte ab heute, je Titel eine Zeile. Die Abstände sind
# großzügig: Foyer rechnet in Ortszeit, die Datenbank hier in UTC.
mysql foyer -e "DELETE FROM media_item WHERE title LIKE 'Kommprobe%';
    INSERT INTO media_item (media_type, title, sort_title, clean_title, year,
                            quality_profile_id, root_folder_id, monitored, added_at) VALUES
    ('movie',  'Kommprobe Film',   'kommprobe film',   'kommprobe film',   2027, 1, 1, 1, NOW()),
    ('series', 'Kommprobe Serie',  'kommprobe serie',  'kommprobe serie',  2027, 1, 1, 1, NOW()),
    ('movie',  'Kommprobe Vorbei', 'kommprobe vorbei', 'kommprobe vorbei', 2026, 1, 1, 1, NOW()),
    ('movie',  'Kommprobe Pause',  'kommprobe pause',  'kommprobe pause',  2027, 1, 1, 0, NOW());"
KID() { mysql -N foyer -e "SELECT id FROM media_item WHERE title = '$1'"; }
KF=$(KID 'Kommprobe Film'); KS=$(KID 'Kommprobe Serie'); KV=$(KID 'Kommprobe Vorbei'); KP=$(KID 'Kommprobe Pause')
mysql foyer -e "UPDATE media_item SET images = '{\"poster\":\"/kommprobe.jpg\"}' WHERE id = $KF;
    INSERT INTO media_group (item_id, number, title) VALUES ($KS, 1, 'Staffel 1');
    INSERT INTO media_unit (item_id, group_id, number, air_date, monitored) VALUES
      ($KF, NULL, NULL, CURDATE() + INTERVAL 30 DAY, 1),
      ($KV, NULL, NULL, CURDATE() - INTERVAL 30 DAY, 1),
      ($KP, NULL, NULL, CURDATE() + INTERVAL 20 DAY, 1);
    INSERT INTO media_unit (item_id, group_id, number, air_date, monitored)
      SELECT $KS, g.id, s.seq, CURDATE() + INTERVAL (3 + 7 * s.seq) DAY, 1
        FROM media_group g, seq_1_to_3 s WHERE g.item_id = $KS;"
UEB=$(curl -s -c $JAR -b $JAR "$BASE/")
DEMN=$(echo "$UEB" | sed -n '/>Demnächst im Programm</,/>Zuletzt hinzugekommen</p')
check "Der Abschnitt heißt jetzt Demnächst im Programm" \
      "$(echo "$UEB" | grep -c '>Heute im Programm<') $(echo "$UEB" | grep -c '>Demnächst im Programm<')" "0 1"
check "Vorgemerkter Film und Serie stehen da, die Serie einmal" \
      "$(echo "$DEMN" | grep -c 'card__title">Kommprobe Film<') $(echo "$DEMN" | grep -c 'card__title">Kommprobe Serie<')" "1 1"
check "Die Serie mit ihrer nächsten Folge" \
      "$(echo "$DEMN" | grep -c 'S01E01') $(echo "$DEMN" | grep -c 'S01E02')" "1 0"
check "Vergangenes und Pausiertes nicht" \
      "$(echo "$DEMN" | grep -cE 'Kommprobe (Vorbei|Pause)')" "0"
check "Nach Termin sortiert: die Serie vor dem Film" \
      "$(echo "$DEMN" | grep -oE 'card__title">Kommprobe (Film|Serie)' | sed 's/.*">//' | tr '\n' '|')" "Kommprobe Serie|Kommprobe Film|"
check "Mit Poster (0.8.42)" \
      "$(echo "$DEMN" | grep -A2 'card__empty">Kommprobe Film<' | grep -c 'image.tmdb.org/t/p/w185/kommprobe.jpg')" "1"
# Am Telefon dieselben Titel unter «Demnächst» (0.8.43). In 0.8.41 und 0.8.42
# überschrieb die Liste des Schreibtischs dort die Filmtermine: leere Kacheln.
HANDYDEMN=$(curl -s -A 'Mozilla/5.0 (Linux; Android 15)' -c $JAR -b $JAR "$BASE/" | sed -n '/<h2>Demnächst</,/<\/section>/p')
check "Telefon: Film und Serie unter Demnächst, die Serie einmal" \
      "$(echo "$HANDYDEMN" | grep -c 'kachel__titel">Kommprobe Film<') $(echo "$HANDYDEMN" | grep -c 'kachel__titel">Kommprobe Serie<')" "1 1"
check "Telefon: die Serie mit ihrer nächsten Folge, keine leere Kachel" \
      "$(echo "$HANDYDEMN" | grep -c '>S01E01<') $(echo "$HANDYDEMN" | grep -c 'kachel__titel"></div>')" "1 0"
check "Telefon: Poster und Termin" \
      "$(echo "$HANDYDEMN" | grep -c 'w185/kommprobe.jpg') $(echo "$HANDYDEMN" | grep -cE 'kachel__sub">ab [0-9]{2}\.[0-9]{2}\.')" "1 2"
mysql foyer -e "DELETE FROM media_unit WHERE item_id IN ($KF, $KS, $KV, $KP);
    DELETE FROM media_group WHERE item_id = $KS;
    DELETE FROM media_item WHERE id IN ($KF, $KS, $KV, $KP);"

echo "== 10  Abmelden"
# Bis 0.8.19 meldete schon ein Aufruf von /logout ab; ein Bild auf einer
# fremden Seite reichte dafür. Jetzt nur noch das Formular mit Merkmal.
TA=$(grep foyer_csrf $JARA | awk '{print $7}')
check "Die Seitenleiste meldet per Formular ab" \
      "$(body $JARA / | grep -c 'method="post" action="/logout"')" "1"
check "Mit dem Merkmal darin" \
      "$(body $JARA / | grep -A1 'action="/logout"' | grep -c "name=\"_token\" value=\"$TA\"")" "1"
check "Am Telefon unter «Mehr» ebenso" \
      "$(curl -s -c $AHJAR -b $AHJAR "$BASE/mehr" | grep -c 'method="post" action="/logout"')" "1"
check "Kein Verweis auf /logout mehr in den Vorlagen" \
      "$(grep -r "href=\"{{ url('/logout')" templates | wc -l)" "0"
check "Ein Aufruf per Verweis meldet nicht ab" \
      "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c $JARA -b $JARA "$BASE/logout")" "302 $BASE/"
check "Ohne Merkmal auch nicht" \
      "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c $JARA -b $JARA -X POST "$BASE/logout")" "302 $BASE/"
check "Die Sitzung besteht weiter" "$(code $JARA /warteschlange)" "200"
check "Mit Merkmal meldet es ab" \
      "$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c $JARA -b $JARA -d "_token=$TA" "$BASE/logout")" "302 $BASE/login"
check "Danach wieder gesperrt"  "$(curl -s -o /dev/null -w '%{redirect_url}' -c $JARA -b $JARA "$BASE/bestand" | grep -c login)" "1"
check "Und die Zeile ist aus der Datenbank verschwunden" \
      "$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_session s JOIN foyer.app_user u ON u.id = s.user_id WHERE u.username = 'anna'")" "0"

echo
echo "== 11  Fernseher"
# Die App auf dem Fernseher öffnet /login/tv: Fernsehansicht einschalten und
# einen Code zeigen. Ein angemeldetes Konto bestätigt ihn; danach meldet sich
# der Fernseher von selbst an, ohne dass ein Kennwort auf ihn kommt.
anmelden() {
    rm -f "$1"
    curl -s -c "$1" -b "$1" "$BASE/login" > /dev/null
    curl -s -o /dev/null -c "$1" -b "$1" \
         -d "_token=$(grep foyer_csrf "$1" | awk '{print $7}')&username=$2&password=${PASSWORT:-einsehrlangespw}" "$BASE/login"
}
TVJAR=/tmp/jar-fernseher.txt
TVUA='Mozilla/5.0 (SMART-TV; LINUX; Tizen 3.0) AppleWebKit/538.1 (KHTML, like Gecko) Version/3.0 TV Safari/538.1'
tv() { curl -s -A "$TVUA" -c $TVJAR -b $TVJAR "$@"; }
codeVon() { grep -oE 'id="code">[A-Z0-9]{3}-[A-Z0-9]{3}<' | grep -oE '[A-Z0-9]{3}-[A-Z0-9]{3}'; }
JTV=/tmp/jar-bruno-koppeln.txt; anmelden $JTV bruno; TJTV=$(grep foyer_csrf $JTV | awk '{print $7}')
ATV=/tmp/jar-anna-koppeln.txt;  anmelden $ATV anna;  TATV=$(grep foyer_csrf $ATV | awk '{print $7}')
koppeln() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$1" -b "$1" "${@:3}" "$BASE$2"; }
rm -f $TVJAR

KOPPEL=$(tv "$BASE/login/tv")
CODE=$(echo "$KOPPEL" | codeVon)
check "Der Fernseher zeigt einen Code aus sechs Zeichen" \
      "$(echo "$CODE" | grep -cE '^[ACDEFGHJKMNPQRTUVWXY34679]{3}-[ACDEFGHJKMNPQRTUVWXY34679]{3}$')" "1"
check "Und nennt, wo man ihn eingibt" "$(echo "$KOPPEL" | grep -c '127.0.0.1:8080/koppeln')" "1"
check "Er schaltet die Fernsehansicht ein" "$(grep -cP 'foyer_ansicht\ttv$' $TVJAR)" "1"
check "Den Kopplungskeks liest kein Skript" "$(grep -c '^#HttpOnly_127.0.0.1.*foyer_kopplung' $TVJAR)" "1"
check "In der Tabelle steht sein Prüfwert, noch ohne Konto" \
      "$(mysql -N -e "SELECT CONCAT(LENGTH(merkmal), ' ', user_id IS NULL, ' ', geraet) FROM foyer.tv_kopplung WHERE code = '${CODE/-/}'")" \
      "44 1 Fernseher (Tizen 3.0)"
check "Solange niemand bestätigt, wartet er" "$(tv "$BASE/login/tv/stand")" '{"status":"wartet"}'
check "Ein zweiter Aufruf zeigt denselben Code" "$(tv "$BASE/login/tv" | codeVon)" "$CODE"
check "Die Anmeldeseite führt den Fernseher zum Code" \
      "$(curl -s -o /dev/null -w '%{redirect_url}' -A "$TVUA" -b $TVJAR "$BASE/login")" "$BASE/login/tv"
check "Die kurze Adresse führt zu den Einstellungen" \
      "$(curl -s -o /dev/null -w '%{redirect_url}' -b $JTV "$BASE/koppeln")" "$BASE/einstellungen/fernseher"
check "Die Seite hat jeder Angemeldete, samt Eintrag im Menü" \
      "$(code $JTV /einstellungen/fernseher) $(body $JTV /einstellungen/fernseher | grep -c 'href="/einstellungen/fernseher"' | awk '{print ($1 > 0) ? "ja" : "nein"}')" "200 ja"
check "Am Telefon steht sie unter «Mehr»" \
      "$(curl -s -c $JHJAR -b $JHJAR "$BASE/mehr" | grep -c 'href="/einstellungen/fernseher"')" "1"

check "Ohne Anmeldung bestätigt niemand" \
      "$(curl -s -o /dev/null -w '%{http_code}' -d "code=$CODE" "$BASE/einstellungen/fernseher") $(mysql -N -e "SELECT user_id IS NULL FROM foyer.tv_kopplung WHERE code = '${CODE/-/}'")" "302 1"
check "Ohne Merkmal auch nicht" "$(koppeln $JTV /einstellungen/fernseher -d "code=$CODE")" "403 "
check "Ein falscher Code wird abgewiesen" \
      "$(koppeln $JTV /einstellungen/fernseher -d "_token=$TJTV&code=AAA-AAA")" "302 $BASE/einstellungen/fernseher?fehler=unbekannt"
check "Ein zu kurzer ebenso" \
      "$(koppeln $JTV /einstellungen/fernseher -d "_token=$TJTV&code=AB")" "302 $BASE/einstellungen/fernseher?fehler=form"
check "Der richtige, klein geschrieben, wird bestätigt" \
      "$(koppeln $JTV /einstellungen/fernseher -d "_token=$TJTV&code=$(echo "$CODE" | tr 'A-Z' 'a-z')")" \
      "302 $BASE/einstellungen/fernseher?ok=gekoppelt"
check "Er gilt jetzt für Bruno" \
      "$(mysql -N -e "SELECT u.username FROM foyer.tv_kopplung k JOIN foyer.app_user u ON u.id = k.user_id WHERE k.code = '${CODE/-/}'")" "bruno"
check "Ein zweites Mal geht er nicht" \
      "$(koppeln $ATV /einstellungen/fernseher -d "_token=$TATV&code=$CODE")" "302 $BASE/einstellungen/fernseher?fehler=unbekannt"

check "Der Fernseher erfährt es beim nächsten Nachfragen" "$(tv "$BASE/login/tv/stand")" '{"status":"gekoppelt"}'
check "Er hat jetzt eine Sitzung und den Gerätehinweis" \
      "$(grep -c 'foyer_session' $TVJAR) $(grep -cP 'foyer_geraet\t1$' $TVJAR)" "1 1"
check "Der Code ist verbraucht" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.tv_kopplung WHERE code = '${CODE/-/}'")" "0"
check "Ein weiteres Nachfragen legt keine zweite Sitzung an" "$(tv "$BASE/login/tv/stand")" '{"status":"abgelaufen"}'
TVPRUEF=$(php -r 'echo base64_encode(hash("sha256", $argv[1], true));' "$(grep foyer_session $TVJAR | awk '{print $7}')")
check "Die Sitzung trägt den Gerätenamen und gilt dreißig Tage" \
      "$(mysql -N -e "SELECT CONCAT(u.username, ' ', s.geraet, ' ', DATEDIFF(s.expires_at, NOW())) FROM foyer.app_session s JOIN foyer.app_user u ON u.id = s.user_id WHERE s.token = '$TVPRUEF'")" \
      "bruno Fernseher (Tizen 3.0) 30"
check "Die App kommt danach gleich zur Übersicht" \
      "$(tv -o /dev/null -w '%{http_code} %{redirect_url}' "$BASE/login/tv")" "302 $BASE/"

for path in / /bestand "/bestand?type=series" /kalender /entdecken /antraege "/eintrag/$SERID"; do
    check "Am Fernseher: $path" \
          "$(tv -o /dev/null -w '%{http_code}' "$BASE$path") $(tv "$BASE$path" | grep -c '<header class="tv-kopf">')" "200 1"
done
check "Am Fernseher führt ein Serienstart zur Suche" \
      "$(tv "$BASE/kalender" | grep -c 'href="/entdecken?art=series&amp;q=Testserienstart"')" "1"
mysql -e "DELETE FROM foyer.upcoming_series;"
check "Auch die Fehlerseite" \
      "$(tv -o /dev/null -w '%{http_code}' "$BASE/gibtsnicht") $(tv "$BASE/gibtsnicht" | grep -c '<header class="tv-kopf">')" "404 1"
check "«Stand» führt ihn zu seinen Anträgen" "$(tv "$BASE/" | grep -c 'href="/antraege" data-tv-id')" "1"
# Seit 0.8.44 zeigt auch der Fernseher unter «Demnächst» das Vorgemerkte,
# nicht mehr die Filmtermine. In 0.8.41 und 0.8.42 standen dort leere Kacheln.
mysql foyer -e "DELETE FROM upcoming_release WHERE tmdb_id = 990001;
    INSERT INTO upcoming_release (tmdb_id, release_type, release_date, title, popularity)
    VALUES (990001, 4, CURDATE() + INTERVAL 20 DAY, 'Terminprobe', 999);
    DELETE FROM media_item WHERE title = 'Fernsehprobe';
    INSERT INTO media_item (media_type, title, sort_title, clean_title, year,
                            quality_profile_id, root_folder_id, monitored, added_at)
    VALUES ('movie', 'Fernsehprobe', 'fernsehprobe', 'fernsehprobe', 2027, 1, 1, 1, NOW());"
FP=$(mysql -N foyer -e "SELECT id FROM media_item WHERE title = 'Fernsehprobe'")
mysql foyer -e "INSERT INTO media_unit (item_id, group_id, number, air_date, monitored)
    VALUES ($FP, NULL, NULL, CURDATE() + INTERVAL 25 DAY, 1)"
TVDEMN=$(tv "$BASE/" | sed -n '/tv-reihe__kopf">Demnächst</,/<\/section>/p')
check "Fernseher: das Vorgemerkte unter Demnächst, keine leere Kachel" \
      "$(echo "$TVDEMN" | grep -c 'tv-kachel__titel">Fernsehprobe<') $(echo "$TVDEMN" | grep -c 'tv-kachel__titel"></div>')" "1 0"
check "Fernseher: keine Filmtermine mehr darunter" "$(echo "$TVDEMN" | grep -c 'Terminprobe')" "0"
mysql foyer -e "DELETE FROM upcoming_release WHERE tmdb_id = 990001;
    DELETE FROM media_unit WHERE item_id = $FP; DELETE FROM media_item WHERE id = $FP;"
ATVTV=/tmp/jar-anna-fernseher.txt
cp $ATV $ATVTV
printf '127.0.0.1\tFALSE\t/\tFALSE\t0\tfoyer_ansicht\ttv\n' >> $ATVTV
check "Den Verwalter zur Warteschlange" \
      "$(curl -s -A "$TVUA" -b $ATVTV "$BASE/" | grep -c 'href="/warteschlange" data-tv-id')" "1"
check "Ohne die App bleibt alles beim Alten" "$(body $JTV / | grep -c 'tv-kopf')" "0"
# Bis 0.8.26 schaltete ein einziger Aufruf von /login/tv am Rechner die
# Fernsehansicht in diesem Browser für ein Jahr ein.
check "Am Rechner gibt es die Fernsehansicht auch mit dem Keks nicht" \
      "$(curl -s -b $ATVTV "$BASE/" | grep -c 'tv-kopf') $(curl -s -o /dev/null -w '%{http_code}' -b $ATVTV "$BASE/")" "0 200"
check "Am Telefon ebenso: dort die Handyansicht" \
      "$(curl -s -A 'Mozilla/5.0 (Linux; Android 15)' -b $ATVTV "$BASE/" | grep -c 'tv-kopf') $(curl -s -A 'Mozilla/5.0 (Linux; Android 15)' -b $ATVTV "$BASE/" | grep -c 'class="tabbar')" "0 1"
check "/login/tv am Rechner führt zum Bestätigen, ohne Keks" \
      "$(curl -s -o /dev/null -w '%{redirect_url}' -b $JTV "$BASE/login/tv") $(curl -s -D - -o /dev/null -b $JTV "$BASE/login/tv" | grep -ci 'set-cookie: foyer_ansicht')" \
      "$BASE/einstellungen/fernseher 0"
check "Ohne Anmeldung zur Anmeldung" "$(curl -s -o /dev/null -w '%{redirect_url}' "$BASE/login/tv")" "$BASE/login"
check "Die Seiten laden tv.js, nicht den Schreibtisch" \
      "$(tv "$BASE/bestand" | grep -c 'assets/tv.js') $(tv "$BASE/bestand" | grep -c 'assets/app.css')" "1 0"

KENNUNG=$(mysql -N -e "SELECT LEFT(SHA2(token, 256), 16) FROM foyer.app_session WHERE token = '$TVPRUEF'")
check "Bruno sieht seinen Fernseher" "$(body $JTV /einstellungen/fernseher | grep -c "value=\"$KENNUNG\"")" "1"
check "Der Administrator sieht ihn auch, samt Konto" \
      "$(body $JAR /einstellungen/fernseher | grep -c "value=\"$KENNUNG\"") $(body $JAR /einstellungen/fernseher | grep -c '<td>Bruno</td>')" "1 1"
check "Anna nicht" "$(body $ATV /einstellungen/fernseher | grep -c "value=\"$KENNUNG\"")" "0"
koppeln $ATV /einstellungen/fernseher/trennen -d "_token=$TATV&geraet=$KENNUNG" > /dev/null
check "Und trennen kann sie ihn auch nicht" "$(tv -o /dev/null -w '%{http_code}' "$BASE/bestand")" "200"
check "Trennen ohne Merkmal geht nicht" "$(koppeln $JTV /einstellungen/fernseher/trennen -d "geraet=$KENNUNG")" "403 "
check "Eine unsinnige Kennung wird abgewiesen" \
      "$(koppeln $JTV /einstellungen/fernseher/trennen -d "_token=$TJTV&geraet=x')")" "302 $BASE/einstellungen/fernseher?fehler=form"
check "Bruno trennt ihn" \
      "$(koppeln $JTV /einstellungen/fernseher/trennen -d "_token=$TJTV&geraet=$KENNUNG")" "302 $BASE/einstellungen/fernseher?ok=getrennt"
check "Die Sitzung ist fort" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_session WHERE token = '$TVPRUEF'")" "0"
check "Der Fernseher landet wieder bei der Anmeldung" "$(tv -o /dev/null -w '%{redirect_url}' "$BASE/bestand")" "$BASE/login"

CODE2=$(tv "$BASE/login/tv" | codeVon)
mysql foyer -e "UPDATE tv_kopplung SET angelegt = NOW() - INTERVAL 11 MINUTE WHERE code = '${CODE2/-/}'"
check "Nach zehn Minuten lässt sich ein Code nicht mehr bestätigen" \
      "$(koppeln $JTV /einstellungen/fernseher -d "_token=$TJTV&code=$CODE2")" "302 $BASE/einstellungen/fernseher?fehler=unbekannt"
check "Der Fernseher erfährt es" "$(tv "$BASE/login/tv/stand")" '{"status":"abgelaufen"}'
CODE3=$(tv "$BASE/login/tv" | codeVon)
check "Und holt sich einen neuen" "$([ -n "$CODE3" ] && [ "$CODE3" != "$CODE2" ] && echo ja)" "ja"
check "Der alte ist aufgeräumt" "$(mysql -N -e "SELECT COUNT(*) FROM foyer.tv_kopplung WHERE code = '${CODE2/-/}'")" "0"
check "Fehlversuche landen im Protokoll" \
      "$(mysql -N -e "SELECT COUNT(*) > 0 FROM foyer.app_log WHERE message LIKE 'Kopplung: %AAAAAA% passte zu keinem offenen Code.'")" "1"

check "tv.js kommt ohne ?. und ?? aus" "$(grep -vE '^\s*(\*|//|/\*)' public/assets/tv.js | grep -cE '\?\.|\?\?')" "0"
check "tv.css ohne :has, Container-Abfragen und color-mix" \
      "$(grep -cE ':has\([^)]|@container|color-mix\([^)]' public/assets/tv.css)" "0"
# Der Fernseher meldet Tizen 3.0 mit Chromium 47. Der kennt keine CSS-Variablen
# (Farben fielen auf Schwarz zurück, Schwarz auf Schwarz: nur das Logo war zu
# sehen), kein Grid, kein gap, kein sticky, kein inset; fetch() schickt dort
# ohne credentials keine Kekse mit, und scrollBy() an Elementen fehlt.
TVCSS=$(perl -0pe 's{/\*.*?\*/}{}gs' public/assets/tv.css)
check "tv.css ohne Variablen, Grid, gap, sticky und inset" \
      "$(echo "$TVCSS" | grep -cE 'var\(--|display: *grid|(^|[^-])gap:|position: *sticky|(^|[ ;])inset:')" "0"
TVJS=$(perl -0pe 's{/\*.*?\*/}{}gs; s{//[^\n]*}{}g' public/assets/tv.js)
check "tv.js ohne scrollBy, Optionen für scrollTo und URLSearchParams" \
      "$(echo "$TVJS" | grep -cE 'scrollBy|scrollTo\(\{|URLSearchParams|querySelectorAll\([^)]*\)\.forEach')" "0"
TVCODE=$(cat public/assets/tv.js templates/tv/*.twig public/assets/js/tv-*.js | grep -vE '^\s*(\*|//)')
check "Jeder Abruf am Fernseher schickt die Kekse mit" \
      "$(echo "$TVCODE" | grep -c 'fetch(') $(echo "$TVCODE" | grep -c "credentials: 'same-origin'")" "5 5"
check "Die Suche am Fernseher lädt Poster über tv.js, nicht über das Skript vom Schreibtisch" \
      "$(grep -c '_entdecken_poster' templates/tv/discover_indexer.twig) $(grep -c 'data-adresse=\"{{ url(.\/entdecken\/poster.) }}\"' templates/tv/discover_indexer.twig)" "0 1"
# Keine Webschrift: Archivo ist eine variable Schrift, die kennt Chromium 47 nicht.
check "Am Fernseher keine Webschrift, sondern seine eigene" \
      "$(grep -c '@font-face' public/assets/tv.css) $(grep -c 'archivo.woff2' templates/tv/base.twig) $(grep -c '^    font-family: sans-serif;' public/assets/tv.css)" "0 0 1"
check "Die App für den Fernseher liegt bei, aufgebaut wie die Vorlage" \
      "$(ls fernseher/config.xml fernseher/index.html fernseher/icon.png fernseher/css/style.css fernseher/js/main.js 2>/dev/null | wc -l | tr -d ' ')" "5"
check "Sie darf überallhin navigieren und ins Netz" \
      "$(grep -c '<tizen:allow-navigation>\*</tizen:allow-navigation>' fernseher/config.xml) $(grep -c 'privilege/internet' fernseher/config.xml)" "1 1"
# Mit allow-navigation sperrt Tizen ohne eigene Richtlinie alles Eingebettete:
# die App zeigte nur ihr Symbol. Ihre eigene Seite kommt ohne aus, Foyers
# Seiten brauchen es.
check "Ihre Seite bettet weder Stil noch Skript ein" "$(grep -cE '<style|<script>' fernseher/index.html)" "0"
check "Sie lädt beides dort, wo die Vorlage es hat" \
      "$(grep -c 'href="css/style.css"' fernseher/index.html) $(grep -c 'src="js/main.js"' fernseher/index.html)" "1 1"
check "Ihre Richtlinie lässt Foyers eingebettete Skripte zu" \
      "$(grep -c "<tizen:content-security-policy>.*script-src \* 'unsafe-inline'.*style-src \* 'unsafe-inline'" fernseher/config.xml)" "1"
check "Und sie öffnet die Fernsehansicht" "$(grep -c "'/login/tv'" fernseher/js/main.js)" "1"
check "Und kommt ohne gap aus, das kennt Chromium 47 nicht" "$(grep -c 'gap:' fernseher/css/style.css)" "0"

echo
echo "== 11b  Hinweis auf einen stehenden Hintergrunddienst (0.8.46)"
# Bis 0.8.45 stand das nur klein auf der Systemseite.
anmelden /tmp/jar-still-a.txt konrad; anmelden /tmp/jar-still-m.txt anna; anmelden /tmp/jar-still-r.txt bruno
puls() { mysql foyer -e "DELETE FROM config WHERE name = 'worker_puls'"
         [ -z "${1:-}" ] || mysql foyer -e "INSERT INTO config (name, value) VALUES ('worker_puls', UNIX_TIMESTAMP() - $1)"; }
still() { curl -s -b "/tmp/jar-still-$1.txt" ${2:+-A "$2"} "$BASE/" | grep -oE 'meldet sich seit [^<]+ nicht|>Zur Systemseite<' | tr '\n' ' '; }
TEL='Mozilla/5.0 (Linux; Android 15)'
puls 7300
check "Der Admin sieht es auf der Startseite, mit Weg zur Systemseite" "$(still a)" "meldet sich seit 2 Stunden nicht >Zur Systemseite< "
check "Am Telefon auch" "$(still a "$TEL")" "meldet sich seit 2 Stunden nicht >Zur Systemseite< "
check "Ein Verwalter ohne den Weg, die Seite ist ihm verschlossen" "$(still m)" "meldet sich seit 2 Stunden nicht "
check "Ein Antragsteller gar nicht" "$(still r)$(still r "$TEL")" ""
puls 900
check "Eine lange Aufgabe löst keinen Fehlalarm aus" "$(still a)" ""
puls 1860
check "Nach einer halben Stunde steht es da" "$(still a)" "meldet sich seit 31 Minuten nicht >Zur Systemseite< "
# Kam der Dienst nach dem Update nicht wieder hoch, gibt es kein Lebenszeichen.
puls
auftrag() { mysql foyer -e "DELETE FROM command; INSERT INTO command (name, status, started_at, ended_at) VALUES
    ('CheckHealth', 'completed', '$1', '$1')"; }
auftrag "$(TZ=Europe/Berlin date -d '-3 hours -5 minutes' '+%F %T')"
check "Ohne Lebenszeichen zählt der jüngste Auftrag" "$(still a)" "meldet sich seit 3 Stunden nicht >Zur Systemseite< "
auftrag "$(TZ=Europe/Berlin date -d '-20 minutes' '+%F %T')"
check "Ist der frisch, gibt es keinen Hinweis" "$(still a)" ""
mysql foyer -e "DELETE FROM command"
check "Und auf einem neuen System auch nicht" "$(still a)" ""

echo "== 12  Protokoll"
warn=$(grep -ciE 'PHP (Warning|Fatal|Parse|Notice)' /tmp/php-server.log)
check "Keine PHP-Fehler im Serverprotokoll" "$warn" "0"
[ "$warn" != "0" ] && grep -iE 'PHP (Warning|Fatal|Parse|Notice)' /tmp/php-server.log | head -5 | sed 's/^/     /'
err=$(mysql -N -e "SELECT COUNT(*) FROM foyer.app_log WHERE level='error'")
check "Keine Fehler im Anwendungsprotokoll" "$err" "0"
[ "$err" != "0" ] && mysql -N -e "SELECT CONCAT('     ', message) FROM foyer.app_log WHERE level='error' LIMIT 5"

echo
printf '%s bestanden, %s fehlgeschlagen\n' "$pass" "$fail"
