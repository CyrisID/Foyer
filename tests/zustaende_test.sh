#!/bin/bash
# Ruft jede Seite in drei Bestandszustaenden auf und prueft, dass keine PHP-
# Meldung entsteht.
#
# Der Anlass: die Uebersichtsseite warf eine Warnung, sobald Eintraege da waren,
# aber noch keine Metadaten. Der uebrige Oberflaechentest laeuft immer gegen
# einen vollstaendigen Bestand und kann das nicht sehen. Die interessanten
# Zustaende sind die unfertigen:
#
#   leer        frisch installiert, noch nichts eingelesen
#   ohne        eingelesen, aber noch ohne Metadaten
#   fertig      mit Metadaten
#
# Aufruf:  bash tests/zustaende_test.sh

set -u
cd "$(dirname "$0")/.."

BASE=http://127.0.0.1:8215
JAR=$(mktemp)
LOG=$(mktemp)

bestanden=0
gescheitert=0

pruefe() {
    if [ "$2" = "$3" ]; then
        printf '  %-48s ok\n' "$1"; bestanden=$((bestanden+1))
    else
        printf '  %-48s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; gescheitert=$((gescheitert+1))
    fi
}

SEITEN="/ /bestand /bestand?view=poster /fehlt /kalender /warteschlange /verlauf
        /antraege /entdecken /system /assistent /assistent/indexer /assistent/client
        /assistent/fertig /einstellungen/darstellung /einstellungen/allgemein
        /einstellungen/metadaten /einstellungen/kalender /einstellungen/umwandlung
        /einstellungen/medien /einstellungen/indexer /einstellungen/clients
        /einstellungen/profile /einstellungen/benutzer /einstellungen/plex

        /bestand?sort=title /bestand?sort=added /bestand?sort=size /bestand?sort=missing
        /bestand?type=movie /bestand?type=series /bestand?type=offen
        /bestand?type=zulauf /bestand?type=ohne-folgen
        /fehlt?pausiert=1 /fehlt?kommend=1 /unter-wunsch
        /warteschlange?art=laeuft /warteschlange?art=erledigt"

# Zur zweiten Halfte der Liste: jede Sortierung und jeder Filter einzeln.
#
# «?sort=size» und «?sort=missing» antworteten mit einer Fehlerseite — das
# ORDER BY stand auf Spaltennamen, die es in der Abfrage nicht mehr gab.
# Gemerkt hat es niemand, weil kein Test diese Werte aufrief; die Seite ohne
# Parameter war ja in Ordnung. Ein Zweig, den nichts aufruft, ist ein Zweig,
# den nichts prueft.

cat > router.php <<'EOF'
<?php
$pfad = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($pfad !== '/' && is_file(__DIR__ . '/public' . $pfad)) { return false; }
require __DIR__ . '/public/index.php';
EOF

trap '[ -n "${SERVER:-}" ] && kill "$SERVER" 2>/dev/null; rm -f "$JAR" "$LOG" router.php' EXIT

frisch_aufsetzen() {
    mysql -e "DROP DATABASE IF EXISTS foyer;
              CREATE DATABASE foyer CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
              GRANT ALL ON foyer.* TO 'foyer'@'127.0.0.1'; FLUSH PRIVILEGES;" 2>/dev/null
    rm -rf var/cache/*
    php -r '
        require "vendor/autoload.php";
        use App\Core\{Database, Migrator, Version};
        $s = require "config/config.php"; date_default_timezone_set("Europe/Berlin");
        $db = new Database($s["db"]); $m = new Migrator($db, "db/migrations");
        foreach ($m->migrate() as $x) {}
        $db->execute("INSERT INTO config (name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)",
            ["app_version", Version::APP]);
        $db->insert("app_user", ["username" => "konrad", "display_name" => "Konrad",
            "role" => "admin", "password_hash" => password_hash("einsehrlangespw", PASSWORD_DEFAULT)]);
    '
}

einlesen() {
    php -r '
        require "vendor/autoload.php";
        use App\Core\{Config, Database, Logger};
        use App\Task\Handler\ScanLibraryTask; use App\Task\TaskProgress;
        $s = require "config/config.php"; date_default_timezone_set("Europe/Berlin");
        $db = new Database($s["db"]);
        $db->insert("root_folder", ["path" => "/tmp/medien/filme", "media_type" => "movie"]);
        $db->insert("root_folder", ["path" => "/tmp/medien/serien", "media_type" => "series"]);
        $id = $db->insert("command", ["name" => "ScanLibrary", "status" => "started"]);
        (new ScanLibraryTask($db, new Config($db, "config/config.php"),
            new Logger($db, "test", false)))->run([], new TaskProgress($db, $id));
    '
}

metadaten() {
    php -r '
        require "vendor/autoload.php"; require "tests/doubles/FakeTmdbHttp.php";
        use App\Core\{Config, Database, Logger, HttpClientInterface};
        use App\Task\Handler\RefreshMetadataTask; use App\Task\TaskProgress;
        use App\Testing\FakeTmdbHttp;
        $s = require "config/config.php"; date_default_timezone_set("Europe/Berlin");
        $db = new Database($s["db"]); $c = new Config($db, "config/config.php");
        $c->saveSetting("tmdb_api_key", "test");
        $c->saveSetting("metadata_provider_movie", "tmdb");
        $c->saveSetting("metadata_provider_series", "tmdb");
        class T extends RefreshMetadataTask {
            protected function httpClient(): HttpClientInterface { return new FakeTmdbHttp(); }
        }
        $id = $db->insert("command", ["name" => "RefreshMetadata", "status" => "started"]);
        (new T($db, $c, new Logger($db, "test", false)))->run([], new TaskProgress($db, $id));
    '
}

durchlaufen() {
    local name="$1"
    : > "$LOG"
    printf '  %s …\n' "$name"

    # Nicht kill ${SERVER:-0} schreiben: beim ersten Aufruf ist SERVER leer,
    # und kill 0 trifft die ganze Prozessgruppe, also auch dieses Skript.
    [ -n "${SERVER:-}" ] && kill "$SERVER" 2>/dev/null

    php -S 127.0.0.1:8215 -t public router.php > "$LOG" 2>&1 &
    SERVER=$!
    sleep 2

    rm -f "$JAR"
    curl -s -m 10 -c "$JAR" -b "$JAR" "$BASE/login" > /dev/null
    local t
    t=$(grep foyer_csrf "$JAR" | awk '{print $7}')
    curl -s -m 10 -o /dev/null -c "$JAR" -b "$JAR" -X POST "$BASE/login" \
         -d "_token=$t&username=konrad&password=einsehrlangespw"

    local fehler=0
    # Der Assistent schliesst sich mit seiner letzten Seite. Fuer jeden Zustand
    # wieder oeffnen, sonst leitet er ab dem zweiten Durchgang nur noch weiter.
    mysql -e "DELETE FROM foyer.config WHERE name = 'einrichtung_abgeschlossen'"
    for pfad in $SEITEN; do
        local code
        code=$(curl -s -m 15 -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE$pfad")
        if [ "$code" != "200" ]; then
            printf '     %s antwortete mit %s\n' "$pfad" "$code"
            fehler=$((fehler+1))
        fi
    done

    kill $SERVER 2>/dev/null
    sleep 1

    pruefe "$name: jede Seite antwortet" "$fehler" "0"

    local meldungen
    meldungen=$(grep -cE 'PHP (Warning|Notice|Deprecated|Fatal|Parse)' "$LOG")
    pruefe "$name: keine PHP-Meldung" "$meldungen" "0"

    if [ "$meldungen" != "0" ]; then
        grep -E 'PHP (Warning|Notice|Deprecated|Fatal|Parse)' "$LOG" | head -4 | sed 's/^/     /'
    fi
}

echo
echo "== Bestandszustände"

frisch_aufsetzen
durchlaufen "leer"

einlesen
durchlaufen "eingelesen, ohne Metadaten"

metadaten
durchlaufen "mit Metadaten"

echo
printf '%s bestanden, %s fehlgeschlagen\n' "$bestanden" "$gescheitert"
[ "$gescheitert" -eq 0 ]
