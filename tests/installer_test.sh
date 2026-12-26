#!/bin/bash
# Spielt eine Installation von null durch: alle sieben Schritte des Installers,
# einschliesslich der beiden Faelle, in denen etwas nicht stimmt.
#
# Vorbedingung: eine leere Datenbank namens foyer und ein beschreibbarer Ordner
# /tmp/medien/filme. Beides legt der Test selbst an.
#
# Aufruf:  bash tests/installer_test.sh

set -u
cd "$(dirname "$0")/.."

BASE=http://127.0.0.1:8120
JAR=$(mktemp)
PASSWORT=${PASSWORT:-einsehrlangespw}

bestanden=0
gescheitert=0

pruefe() {
    if [ "$2" = "$3" ]; then
        printf '  %-50s ok\n' "$1"; bestanden=$((bestanden+1))
    else
        printf '  %-50s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; gescheitert=$((gescheitert+1))
    fi
}

# Die Überschrift einer Seite und die Meldung darüber, zum Vergleichen.
titel()   { grep -o '<h2>[^<]*' | head -1 | cut -c5-; }
hole()  { curl -s -c "$JAR" -b "$JAR" "$BASE/install.php$1"; }
sende() { curl -s -o /dev/null -w '%{redirect_url}' -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" -d "$1"; }

# Ausgangszustand herstellen
mysql -e "DROP DATABASE IF EXISTS foyer;
          CREATE DATABASE foyer CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
          GRANT ALL ON foyer.* TO 'foyer'@'127.0.0.1'; FLUSH PRIVILEGES;" 2>/dev/null
rm -f config/config.php var/installed.lock
rm -rf var/cache/*
mkdir -p /tmp/medien/filme

php -S 127.0.0.1:8120 -t public > /tmp/installer-server.log 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null; rm -f "$JAR"' EXIT
sleep 2

echo
echo "== 1  Voraussetzungen"

pruefe "Ohne Installation führt die Startseite zum Installer" \
       "$(curl -s -o /dev/null -w '%{redirect_url}' "$BASE/" | grep -c install)" "1"

# Der Pfad muss absolut sein: ein blosses «install.php» führte von einer
# tieferen Adresse aus im Kreis.
pruefe "Eine tiefere Adresse ebenso, ohne Kreis" \
       "$(curl -s -o /dev/null -L --max-redirs 5 -w '%{num_redirects} %{url_effective}' "$BASE/einstellungen/plex")" \
       "1 $BASE/install.php"

# Vorgreifen darf man nicht. «?step=media» endete ohne Konfiguration in einer
# leeren Seite, «?step=done» und jeder unbekannte Name behaupteten «Fertig».
for schritt in schema admin media worker done unsinn; do
    pruefe "Ohne Konfiguration führt «$schritt» zur Datenbank" "$(hole "?step=$schritt" | titel)" "Datenbank"
done

# Ohne den Ordner vendor läuft keine Klasse. Die Seite steht dann für sich, und
# zwar ohne Fehlerstatus: IIS zeigte sonst seine eigene.
leer=$(mktemp -d); mkdir "$leer/public"; cp public/install.php "$leer/public/"
pruefe "Fehlende Abhängigkeiten werden erklärt" \
       "$(php "$leer/public/install.php" | grep -c 'Es fehlen Programmteile\|github.com/CyrisID/Foyer/releases')" "2"
rm -r "$leer"

seite=$(hole '?step=requirements')
pruefe "PHP-Version wird geprüft"          "$(echo "$seite" | grep -c 'PHP 8.3 oder neuer')" "1"
pruefe "PHP für die Befehlszeile wird gesucht" "$(echo "$seite" | grep -c 'Befehlszeile')" "1"
pruefe "Schreibrecht auf var/backup wird geprüft" "$(echo "$seite" | grep -c 'var/backup')" "1"
# var selbst, nicht nur seine Unterordner: dorthin kommt die Sperrdatei.
pruefe "Schreibrecht auf var selbst wird geprüft" \
       "$(echo "$seite" | grep -c 'Schreibrecht auf var ')" "1"
pruefe "Der Schrittbalken hat sieben Stufen" "$(echo "$seite" | grep -oc '<div data-state=')" "7"

# Nach dem Schritt Prüfung laufen nur noch die Pflichtpunkte: die Netzprobe
# wartet ohne Internet bis zu zwanzig Sekunden, und das in jedem Schritt.
pruefe "Danach laufen nur noch die Pflichtpunkte" \
       "$(php -r 'require "vendor/autoload.php"; $p = (new App\Setup\Requirements("."))->pflicht();
          echo count($p) >= 14 && array_filter($p, fn ($x) => !$x->mandatory) === [] ? "ja" : "nein";')" "ja"

echo
echo "== 2  Datenbank und Schema"

# Nur MariaDB ab 10.6. MySQL kennt «ADD COLUMN IF NOT EXISTS» nicht und blieb
# mitten im Schema stehen.
pruefe "MariaDB ab 10.6 taugt, ältere und MySQL nicht" \
       "$(php -r 'require "vendor/autoload.php"; foreach (["10.6.12-MariaDB", "5.5.5-10.11.6-MariaDB-0+deb12u1",
          "12.0.2-MariaDB", "10.5.23-MariaDB-log", "5.5.5-10.4.1-MariaDB", "8.4.2", ""] as $v)
          echo App\Setup\Installer::versionTaugt($v) ? "ja " : "nein ";')" "ja ja ja nein nein nein nein "
pruefe "Das Unterverzeichnis kommt in jeder Schreibweise richtig an" \
       "$(php -r 'require "vendor/autoload.php"; foreach (["", "/", "foyer", "/foyer/", "https://server.example/foyer/",
          "https://server.example"] as $u) echo "[", App\Setup\Installer::unterverzeichnis($u), "]";')" \
       "[][][/foyer][/foyer][/foyer][]"

datenbank() {  # Name, Zeitzone
    curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" -d "action=database&host=127.0.0.1&port=3306&name=$1" \
         -d "user=foyer&password=testpw&timezone=$2&instance_name=Foyer&url_base="
}

# Eine Datenbank ohne Rechte daran zeigt der Server nicht. «Gibt es nicht»
# allein schickte den in die Irre, der nur die Rechte vergessen hat.
seite=$(datenbank foyer_fehlt Europe/Berlin)
pruefe "Fehlt die Datenbank, stehen beide Befehle da" \
       "$(echo "$seite" | grep -c 'CREATE DATABASE IF NOT EXISTS foyer_fehlt\|GRANT ALL PRIVILEGES ON foyer_fehlt')" "2"

mysql -e "DROP DATABASE IF EXISTS foyer_fremd; CREATE DATABASE foyer_fremd; CREATE TABLE foyer_fremd.kunden (id INT);
          GRANT ALL ON foyer_fremd.* TO 'foyer'@'127.0.0.1'; FLUSH PRIVILEGES;" 2>/dev/null
pruefe "Eine Datenbank mit fremden Tabellen wird abgelehnt" \
       "$(datenbank foyer_fremd Europe/Berlin | grep -c 'eigene, leere Datenbank')" "1"
pruefe "Und bleibt unberührt" "$(mysql -N foyer_fremd -e 'SHOW TABLES' 2>/dev/null)" "kunden"
mysql -e "DROP DATABASE foyer_fremd" 2>/dev/null

pruefe "Eine unbekannte Zeitzone wird gemeldet" "$(datenbank foyer Europa/Berlin | grep -c 'kennt PHP nicht')" "1"
pruefe "Bis hierher steht noch keine Konfiguration" "$([ -f config/config.php ] && echo ja || echo nein)" "nein"

ziel=$(sende "action=database&host=127.0.0.1&port=3306&name=foyer&user=foyer&password=testpw&timezone=Europe/Berlin&instance_name=Lichtspiel&url_base=foyer")
pruefe "Verbindung angenommen"             "$(echo "$ziel" | grep -c 'step=schema')" "1"
pruefe "Konfigurationsdatei geschrieben"   "$([ -f config/config.php ] && echo ja || echo nein)" "ja"

pruefe "Das Unterverzeichnis steht mit Schrägstrich darin" \
       "$(php -r 'echo (require "config/config.php")["app"]["url_base"];')" "/foyer"
sende "action=database&host=127.0.0.1&port=3306&name=foyer&user=foyer&password=testpw&timezone=Europe/Berlin&instance_name=Lichtspiel&url_base=" > /dev/null

ziel=$(sende "action=schema")
pruefe "Nach dem Schema kommt das Konto" "$(echo "$ziel" | grep -c 'step=admin')" "1"
pruefe "Der Name der Instanz ist übernommen" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='instance_name'" 2>/dev/null)" "Lichtspiel"
pruefe "Schema auf dem aktuellen Stand" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='schema_version'" 2>/dev/null)" \
       "$(php -r 'require "vendor/autoload.php"; echo App\Core\Version::SCHEMA;')"

echo
echo "== 3  Konto und Medien"

# Abgelehnt heisst: dasselbe Formular noch einmal, mit den Eingaben. Bisher
# stand danach wieder der Schritt Schema da.
seite=$(curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php?step=schema" \
        -d "action=admin&display_name=Konrad" --data-urlencode "username=Jörg" -d "password=$PASSWORT")
pruefe "Ein ungültiger Benutzername führt zum Konto zurück" "$(echo "$seite" | titel)" "Administrator anlegen"
pruefe "Mit Begründung und den Eingaben" \
       "$(echo "$seite" | grep -c '3 bis 64 Zeichen: Buchstaben ohne Umlaute, Ziffern, Punkt, Strich und Unterstrich. Der\|value="Jörg"\|value="Konrad"')" "3"

ziel=$(sende "action=admin&username=konrad&display_name=Konrad&password=$PASSWORT")
pruefe "Nach dem Konto kommen die Medien"  "$(echo "$ziel" | grep -c 'step=media')" "1"
pruefe "Die Installation ist noch nicht gesperrt" \
       "$([ -f var/installed.lock ] && echo ja || echo nein)" "nein"

# Der Schritt legt das erste Konto an, nicht weitere. Nach gelöschter Sperre
# nahm er bisher jedes Formular an und legte Administratoren dazu.
antwort=$(curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" \
          -d "action=admin&username=zweiter&display_name=Zweiter&password=$PASSWORT")
pruefe "Ein zweites Administratorkonto wird abgelehnt" "$(echo "$antwort" | grep -c 'Es gibt schon ein Administratorkonto')" "1"
pruefe "Und nicht angelegt" "$(mysql -N foyer -e "SELECT COUNT(*) FROM app_user WHERE username='zweiter'")" "0"

# Steht schon eine Konfiguration, nimmt die Einrichtung Eingaben nur noch aus
# dem eigenen Netz an. Die Prüfung selbst, ohne Server davor:
heimnetz=$(php -r '
    require "vendor/autoload.php";
    $f = [\App\Setup\Installer::class, "ausDemHeimnetz"];
    echo implode(" ", array_map(static fn ($p) => $f(...$p) ? "heim" : "fremd", [
        ["127.0.0.1"], ["192.168.1.20"], ["10.0.0.5"], ["172.16.1.1"], ["::1"], ["fe80::1"], ["fd00::7"],
        ["::ffff:192.168.1.5"], ["2a00:1450:1:2::5", "2a00:1450:1:2::1"], ["fe80::1%11"], ["100.64.1.2"],
        ["8.8.8.8"], ["172.32.0.1"], ["::ffff:8.8.8.8"], ["2a00:1450:9:9::5", "2a00:1450:1:2::1"], ["2a00:1450::1"], [""],
        ["100.128.0.1"],
    ]));')
pruefe "Heimnetz: Loopback, privat, link-lokal (auch mit Zone), ULA, /64, CGNAT" \
       "$(echo "$heimnetz" | cut -d' ' -f1-11)" "heim heim heim heim heim heim heim heim heim heim heim"
pruefe "Fremd: öffentlich, anderes /64, leer" \
       "$(echo "$heimnetz" | cut -d' ' -f12-18)" "fremd fremd fremd fremd fremd fremd fremd"
pruefe "Der Installer wendet sie an, sobald es eine Konfiguration gibt" \
       "$(grep -c "Installer::ausDemHeimnetz(" public/install.php)" "1"

# Hinter einem Proxy auf demselben Rechner (IIS mit ARR, nginx) kommt jede
# Anfrage als Loopback an. Bis 0.8.12 galt sie damit als eigenes Netz; jetzt
# zaehlt, wen der Proxy weiterreicht, und nur dann, wenn die Verbindung selbst
# von diesem Rechner kommt. Jede Angabe muss passen: nginx setzt oft nur
# X-Real-IP und reicht ein erfundenes X-Forwarded-For unveraendert durch.
absender=$(php -r '
    require "vendor/autoload.php";
    $a = static fn (array $s): string => implode(",", array_map(
        static fn (string $x): string => $x === "" ? "?" : $x, \App\Web\Anfrage::absenderAdressen($s)));
    echo implode(" ", [
        $a(["REMOTE_ADDR" => "8.8.8.8", "HTTP_X_FORWARDED_FOR" => "192.168.1.5"]),
        $a(["REMOTE_ADDR" => "127.0.0.1", "HTTP_X_FORWARDED_FOR" => "192.168.1.5, 8.8.8.8"]),
        $a(["REMOTE_ADDR" => "127.0.0.1", "HTTP_X_FORWARDED_FOR" => "8.8.8.8:54321"]),
        $a(["REMOTE_ADDR" => "::1", "HTTP_FORWARDED" => "for=192.0.2.60;proto=http, for=\"[2001:db8::1]:4711\""]),
        $a(["REMOTE_ADDR" => "127.0.0.1", "HTTP_X_REAL_IP" => "10.0.0.7"]),
        $a(["REMOTE_ADDR" => "127.0.0.1", "HTTP_X_FORWARDED_FOR" => "unsinn"]),
        $a(["REMOTE_ADDR" => "127.0.0.1"]),
        $a(["REMOTE_ADDR" => "127.0.0.1", "HTTP_X_FORWARDED_FOR" => "192.168.1.5", "HTTP_X_REAL_IP" => "8.8.8.8"]),
    ]);')
pruefe "Von aussen gesetzte Kopfzeilen zählen nicht" "$(echo "$absender" | cut -d' ' -f1)" "8.8.8.8"
pruefe "Hinter dem Proxy der letzte Eintrag, ohne Port" "$(echo "$absender" | cut -d' ' -f2-3)" "8.8.8.8 8.8.8.8"
pruefe "Auch aus «Forwarded» und «X-Real-IP»" "$(echo "$absender" | cut -d' ' -f4-5)" "2001:db8::1 10.0.0.7"
pruefe "Unbrauchbares zählt als unbekannt, ohne Angabe der Rechner selbst" \
       "$(echo "$absender" | cut -d' ' -f6-7)" "? 127.0.0.1"
pruefe "Mehrere Angaben kommen alle zurück" "$(echo "$absender" | cut -d' ' -f8)" "192.168.1.5,8.8.8.8"
von_aussen() {
    curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" "$@" \
         -d "action=ordner&path=/tmp/medien/filme&media_type=movie" | grep -c 'nur aus dem eigenen Netz an'
}
pruefe "Eine Anfrage von aussen hinter dem Proxy wird abgewiesen" "$(von_aussen -H 'X-Forwarded-For: 8.8.8.8')" "1"
pruefe "Auch mit einer erfundenen Heimnetzadresse daneben" \
       "$(von_aussen -H 'X-Forwarded-For: 192.168.1.5' -H 'X-Real-IP: 8.8.8.8')" "1"
pruefe "Und mit einer unbrauchbaren Angabe" "$(von_aussen -H 'X-Forwarded-For: unsinn')" "1"
pruefe "Und legt nichts an" "$(mysql -N foyer -e 'SELECT COUNT(*) FROM root_folder' 2>/dev/null)" "0"

seite=$(hole '?step=media')
pruefe "Die Uhrenprobe wird gezeigt"       "$(echo "$seite" | grep -c 'Uhrenprobe')" "1"
pruefe "Die Uhren stimmen überein"         "$(echo "$seite" | grep -c 'so soll es sein')" "1"

sende "action=ordner&path=/tmp/gibtsnicht&media_type=both" > /dev/null
pruefe "Ein nicht vorhandener Ordner wird abgelehnt" \
       "$(mysql -N foyer -e 'SELECT COUNT(*) FROM root_folder' 2>/dev/null)" "0"

# Fast jeder braucht zwei Ordner: einen für Filme, einen für Serien.
mkdir -p /tmp/medien/serien
ziel=$(sende "action=ordner&path=/tmp/medien/filme&media_type=movie")
pruefe "Nach dem Anlegen bleibt der Schritt stehen" "$(echo "$ziel" | grep -c 'step=media')" "1"
sende "action=ordner&path=/tmp/medien/serien&media_type=series" > /dev/null
pruefe "Zwei Wurzelordner angelegt" \
       "$(mysql -N foyer -e 'SELECT COUNT(*) FROM root_folder' 2>/dev/null)" "2"
pruefe "Mit getrennten Arten" \
       "$(mysql -N foyer -e "SELECT GROUP_CONCAT(media_type ORDER BY media_type) FROM root_folder" 2>/dev/null)" "movie,series"

seite=$(hole '?step=media')
pruefe "Beide stehen in der Liste" \
       "$(echo "$seite" | grep -c '/tmp/medien/')" "2"
pruefe "Die Dolby-Vision-Umwandlung steht im Schritt, ab Werk aus" \
       "$(echo "$seite" | grep -c 'name="umwandlung_aktiv" value="1">')" "1"

# Einer davon war ein Versehen und muss wieder weg können.
verwirrt=$(mysql -N foyer -e "SELECT id FROM root_folder ORDER BY id DESC LIMIT 1" 2>/dev/null)
sende "action=ordner-weg&id=$verwirrt" > /dev/null
pruefe "Ein Ordner lässt sich wieder entfernen" \
       "$(mysql -N foyer -e 'SELECT COUNT(*) FROM root_folder' 2>/dev/null)" "1"
sende "action=ordner&path=/tmp/medien/serien&media_type=series" > /dev/null

ziel=$(sende "action=media&metadata_provider=tmdb&metadata_key=probe123")
pruefe "Die Metadaten führen weiter"  "$(echo "$ziel" | grep -c 'step=worker')" "1"
pruefe "Der Schlüssel der gewählten Quelle ist gespeichert" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='tmdb_api_key'" 2>/dev/null)" "probe123"
pruefe "Und die Quelle selbst" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='metadata_provider_movie'" 2>/dev/null)" "tmdb"
pruefe "Ohne Haken bleibt die Umwandlung aus" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='umwandlung_aktiv'" 2>/dev/null)" "0"
sende "action=media&metadata_provider=tmdb&metadata_key=probe123&umwandlung_aktiv=1" > /dev/null
pruefe "Mit Haken wird sie eingeschaltet" \
       "$(mysql -N foyer -e "SELECT value FROM config WHERE name='umwandlung_aktiv'" 2>/dev/null)" "1"
pruefe "Und der Schritt zeigt sie danach eingeschaltet" \
       "$(hole '?step=media' | grep -c 'name="umwandlung_aktiv" value="1" checked>')" "1"

echo
echo "== 4  Hintergrunddienst"

seite=$(hole '?step=worker')
pruefe "Der noch nicht laufende Dienst wird erkannt" "$(echo "$seite" | grep -c 'läuft noch nicht')" "1"
pruefe "Die Befehle nennen den echten Programmpfad" \
       "$(echo "$seite" | grep -c 'bin/worker.php')" "1"
pruefe "Die Befehle nennen den gefundenen PHP-Pfad" \
       "$(echo "$seite" | grep -c "$(php -r 'require "vendor/autoload.php"; echo (new App\Setup\Requirements("."))->phpCliPfad();')")" "1"
# Einfache Anführungszeichen verbraucht die Eingabeaufforderung, NSSM bekäme
# aus «C:\Program Files» zwei Argumente.
pruefe "Ein Pfad mit Leerzeichen kommt bei NSSM am Stück an" \
       "$(php -r 'require "vendor/autoload.php"; echo App\Setup\SetupAdvice::nssmArgument("C:/Program Files/w.php"),
          " ", App\Setup\SetupAdvice::nssmArgument("C:/foyer/w.php");')" \
       '"""C:/Program Files/w.php""" "C:/foyer/w.php"'
pruefe "Es gibt einen Weg ohne Zusatzsoftware" \
       "$([ "$(echo "$seite" | grep -c 'Ohne Zusatzsoftware\|systemd')" -ge 1 ] && echo ja || echo nein)" "ja"

echo
echo "== 5  Abschluss"

# Lässt sich die Sperrdatei nicht anlegen, muss das sichtbar werden statt
# still im Serverprotokoll zu landen: ohne sie gilt die Installation als
# unfertig und der Installer bleibt für jeden erreichbar.
# Lässt sich die Sperrdatei nicht anlegen, muss das sichtbar werden statt still
# im Serverprotokoll zu landen: ohne sie gilt die Installation als unfertig und
# der Installer bleibt für jeden erreichbar.
if [ "$(id -u)" = "0" ]; then
    echo "  (übersprungen: als root greifen Dateirechte nicht)"
else
    chmod a-w var
    seite=$(curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" -d "action=finish")
    chmod u+w var
    pruefe "Eine gescheiterte Sperrdatei wird gemeldet" \
           "$(echo "$seite" | grep -c 'Sperrdatei')" "1"
    pruefe "Mit dem Hinweis auf die Berechtigung" \
           "$(echo "$seite" | grep -c 'icacls')" "1"
    pruefe "Und die Installation gilt weiter als offen" \
           "$([ -f var/installed.lock ] && echo ja || echo nein)" "nein"
fi

# Die Schlussseite ist die Antwort auf den Knopf. Als Umleitung griff schon die
# Sperre: niemand bekam sie zu sehen, und den Weg zum Assistenten auch nicht.
seite=$(curl -s -c "$JAR" -b "$JAR" -X POST "$BASE/install.php" -d "action=finish")
pruefe "Der Abschluss zeigt die Schlussseite" "$(echo "$seite" | titel)" "Fertig"
pruefe "Mit dem Weg zum Assistenten" "$(echo "$seite" | grep -c 'href="./assistent"')" "1"
pruefe "Die Installation ist gesperrt"     "$([ -f var/installed.lock ] && echo ja || echo nein)" "ja"
pruefe "Ein erneuter Aufruf führt zur Anwendung" \
       "$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JAR" -b "$JAR" "$BASE/install.php" | grep -c '/$')" "1"
pruefe "Die Anwendung ist erreichbar" \
       "$(curl -s -o /dev/null -w '%{redirect_url}' "$BASE/" | grep -c login)" "1"

# Die erste Anmeldung führt zum Assistenten: er steht in keinem Menü, und
# zwischen Installer und ihm liegt die Anmeldung.
anmelden() {
    local keks; keks=$(mktemp)
    local merkmal; merkmal=$(curl -s -c "$keks" "$BASE/login" | grep -o 'name="_token" value="[^"]*' | cut -d'"' -f4)
    curl -s -o /dev/null -w '%{redirect_url}' -b "$keks" -c "$keks" -X POST "$BASE/login" \
         -d "username=konrad&password=$PASSWORT" --data-urlencode "_token=$merkmal"
    rm -f "$keks"
}
pruefe "Die erste Anmeldung führt zum Assistenten" "$(anmelden)" "$BASE/assistent"
mysql foyer -e "INSERT INTO config (name, value) VALUES ('einrichtung_abgeschlossen', '1')
                ON DUPLICATE KEY UPDATE value = '1'" 2>/dev/null
pruefe "Ist er durchlaufen, geht es zur Übersicht" "$(anmelden)" "$BASE/"

fehler=$(grep -ciE 'PHP (Warning|Fatal|Parse)' /tmp/installer-server.log)
pruefe "Keine PHP-Fehler im Serverprotokoll" "$fehler" "0"
[ "$fehler" != "0" ] && grep -iE 'PHP (Warning|Fatal|Parse)' /tmp/installer-server.log | head -3 | sed 's/^/     /'

echo
printf '%s bestanden, %s fehlgeschlagen\n' "$bestanden" "$gescheitert"
[ "$gescheitert" -eq 0 ]
