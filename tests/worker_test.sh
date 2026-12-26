#!/bin/bash
# Prueft den Worker unter den Bedingungen, unter denen er spaeter laeuft:
# eine Aufgabe stuerzt ab, der Dienst wird hart beendet, die Datenbank faellt
# kurz weg. Das sind die drei Faelle, die einem unbeaufsichtigten Dienst
# tatsaechlich passieren und die sich nur im laufenden Betrieb zeigen.
#
# Aufruf:  bash tests/worker_test.sh

set -u
cd "$(dirname "$0")/.."

bestanden=0
gescheitert=0

pruefe() {
    if [ "$2" = "$3" ]; then
        printf '  %-52s ok\n' "$1"; bestanden=$((bestanden+1))
    else
        printf '  %-52s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; gescheitert=$((gescheitert+1))
    fi
}

db() { mysql -N foyer -e "$1" 2>/dev/null; }

wegraeumen() {
    for p in $(ps -eo pid,args | grep 'bin/worker' | grep -v grep | awk '{print $1}'); do
        kill -9 "$p" 2>/dev/null
    done
    rm -f src/Task/Handler/PruefKaputtTask.php src/Task/Handler/PruefLangsamTask.php \
        src/Task/Handler/PruefAbsturzTask.php var/abbrueche.json
}
trap wegraeumen EXIT

# Drei Aufgaben nur fuer diesen Test. Der Worker findet sie nur, wenn sie in
# der Registry stehen, also wird sie zeitweise ergaenzt.
#
# Statt einer Sicherung in /tmp entfernt der Test seine Eintraege jedes Mal
# selbst. Eine Sicherung ueberlebt einen abgebrochenen Lauf und enthaelt dann
# beim naechsten Mal genau die Eintraege, die sie zuruecknehmen sollte.
registry_saeubern() {
    grep -v 'Pruef' src/Task/Registry.php > /tmp/registry-sauber.php \
        && mv /tmp/registry-sauber.php src/Task/Registry.php
}

registry_saeubern

cat > src/Task/Handler/PruefKaputtTask.php <<'EOF'
<?php
namespace App\Task\Handler;
use App\Task\{AbstractTask, TaskProgress};
final class PruefKaputtTask extends AbstractTask {
    public static function name(): string { return 'PruefKaputt'; }
    public function run(array $body, TaskProgress $progress): void {
        $progress->report(50, 'gleich knallt es');
        throw new \RuntimeException('Absichtlich kaputt.');
    }
}
EOF

cat > src/Task/Handler/PruefAbsturzTask.php <<'EOF'
<?php
namespace App\Task\Handler;
use App\Task\{AbstractTask, TaskProgress};
final class PruefAbsturzTask extends AbstractTask {
    public static function name(): string { return 'PruefAbsturz'; }
    public function run(array $body, TaskProgress $progress): void {
        $progress->report(10, str_repeat('ä', 600));
        exit(255);
    }
}
EOF

cat > src/Task/Handler/PruefLangsamTask.php <<'EOF'
<?php
namespace App\Task\Handler;
use App\Task\{AbstractTask, TaskProgress};
final class PruefLangsamTask extends AbstractTask {
    public static function name(): string { return 'PruefLangsam'; }
    public function run(array $body, TaskProgress $progress): void {
        for ($i = 0; $i < 120; $i++) { $progress->report($i, "Schritt $i"); sleep(1); }
    }
}
EOF

python3 - <<'PY'
import pathlib
p = pathlib.Path('src/Task/Registry.php')
s = p.read_text()
s = s.replace("        'ScanLibrary'     => ScanLibraryTask::class,",
              "        'PruefAbsturz'    => \\App\\Task\\Handler\\PruefAbsturzTask::class,\n"
              "        'PruefKaputt'     => \\App\\Task\\Handler\\PruefKaputtTask::class,\n"
              "        'PruefLangsam'    => \\App\\Task\\Handler\\PruefLangsamTask::class,\n"
              "        'ScanLibrary'     => ScanLibraryTask::class,")
p.write_text(s)
PY

db "DELETE FROM command; DELETE FROM app_log; UPDATE scheduled_task SET enabled = 0;"

# --- 0  Selbstpruefung ------------------------------------------------------

echo
echo "== 0  Selbstprüfung"

# Die Selbstprüfung bemängelt zu Recht, wenn keine Aufgabe aktiv ist. Für
# diesen Abschnitt gilt also der Ausgangszustand einer frischen Installation.
db "UPDATE scheduled_task SET enabled = 1;"

php bin/worker.php --pruefen > /tmp/worker-pruefung.txt 2>&1
pruefe "Bei heiler Einrichtung Rückgabewert 0" "$?" "0"
pruefe "Und die Meldung sagt es"  "$(grep -c 'Der Dienst kann starten' /tmp/worker-pruefung.txt)" "1"
pruefe "Der Schemastand wird geprüft" "$(grep -c 'Schemastand' /tmp/worker-pruefung.txt)" "1"
pruefe "Die Uhren werden verglichen" "$(grep -c 'Uhren von PHP und Datenbank' /tmp/worker-pruefung.txt)" "1"

# Ohne Sperrdatei muss der Worker mit Fehlercode enden. Mit Rückgabewert 0
# hielte ein Dienstmanager das für ein sauberes Ende statt für einen Fehlstart.
mv var/installed.lock /tmp/foyer-lock-beiseite
php bin/worker.php --once > /tmp/worker-ohne-sperre.txt 2>&1
pruefe "Ohne Sperrdatei Rückgabewert 1" "$?" "1"
pruefe "Mit einer Meldung, die weiterhilft" \
       "$(grep -c 'installed.lock' /tmp/worker-ohne-sperre.txt)" "1"
pruefe "Und dem Verweis auf die Selbstprüfung" \
       "$(grep -c -- '--pruefen' /tmp/worker-ohne-sperre.txt)" "1"
mv /tmp/foyer-lock-beiseite var/installed.lock

mv config/config.php /tmp/foyer-cfg-beiseite
php bin/worker.php --pruefen > /tmp/worker-ohne-cfg.txt 2>&1
pruefe "Ohne Konfiguration Rückgabewert 1" "$?" "1"
pruefe "Mit dem Hinweis auf das Arbeitsverzeichnis" \
       "$(grep -c 'AppDirectory' /tmp/worker-ohne-cfg.txt)" "1"
mv /tmp/foyer-cfg-beiseite config/config.php

# --- 1  Eine Aufgabe stuerzt ab -------------------------------------------

echo
echo "== 1  Eine Aufgabe stürzt ab"

php -r '
require "vendor/autoload.php"; use App\Core\Database; use App\Task\CommandQueue;
$s = require "config/config.php"; date_default_timezone_set($s["app"]["timezone"]);
$q = new CommandQueue(new Database($s["db"]));
$q->push("PruefKaputt", [], 1); $q->push("CheckHealth", [], 2);'

timeout 60 php bin/worker.php --once > /tmp/worker-1.log 2>&1

pruefe "Die kaputte Aufgabe ist als fehlgeschlagen vermerkt" \
       "$(db "SELECT status FROM command WHERE name='PruefKaputt'")" "failed"
pruefe "Die Ausnahme wurde mitprotokolliert" \
       "$(db "SELECT IF(exception IS NOT NULL AND exception <> '', 'ja', 'nein') FROM command WHERE name='PruefKaputt'")" "ja"
pruefe "Der Worker hat danach weitergearbeitet" \
       "$(db "SELECT status FROM command WHERE name='CheckHealth'")" "completed"

# --- 1b  Ein Auftrag reisst den Dienst jedes Mal mit ------------------------

echo
echo "== 1b  Ein Auftrag reißt den Dienst jedes Mal mit"

# Bis 0.8.45 kam er nach jedem Neustart wieder als erster dran, endlos. Seine
# Meldung ist hier laenger, als die Spalte fasst; auch daran scheiterte der
# Neustart.
db "DELETE FROM command; DELETE FROM config WHERE name = 'worker_puls';
    INSERT INTO command (name, status, priority, queued_at) VALUES
      ('PruefAbsturz', 'queued', 1, NOW()), ('CheckHealth', 'queued', 2, NOW());"
rm -f var/abbrueche.json

for lauf in 1 2 3; do
    timeout 60 php bin/worker.php --once > /tmp/worker-1b.log 2>&1
done
pruefe "Dreimal wird er versucht" \
       "$(db "SELECT GROUP_CONCAT(status ORDER BY id) FROM command")" "started,queued"
pruefe "Die lange Meldung ist gekürzt" \
       "$(db "SELECT CHAR_LENGTH(message) FROM command WHERE name='PruefAbsturz'")" "500"

timeout 60 php bin/worker.php --once > /tmp/worker-1b.log 2>&1
pruefe "Dann ist Schluss, und der nächste Auftrag läuft" \
       "$(db "SELECT GROUP_CONCAT(status ORDER BY id) FROM command")" "failed,completed"
pruefe "Der Grund steht am Auftrag und im Protokoll" \
       "$(db "SELECT COUNT(*) FROM command WHERE message LIKE '%3-mal beendet%'") $(db "SELECT COUNT(*) FROM app_log WHERE level='error' AND message LIKE '%PruefAbsturz%dreimal beendet%'")" "1 1"
pruefe "Gezählt wird nur, solange es nötig ist" "$([ -f var/abbrueche.json ] && echo ja || echo nein)" "nein"
pruefe "Der Dienst hat ein Lebenszeichen hinterlassen" \
       "$(db "SELECT UNIX_TIMESTAMP() - value < 60 FROM config WHERE name = 'worker_puls'")" "1"

# --- 2  Der Dienst wird hart beendet ---------------------------------------

echo
echo "== 2  Der Dienst wird hart beendet"

db "DELETE FROM command;"
php -r '
require "vendor/autoload.php"; use App\Core\Database; use App\Task\CommandQueue;
$s = require "config/config.php"; date_default_timezone_set($s["app"]["timezone"]);
(new CommandQueue(new Database($s["db"])))->push("PruefLangsam", [], 1);'

setsid php bin/worker.php > /tmp/worker-2.log 2>&1 < /dev/null &
sleep 6

pruefe "Die Aufgabe läuft" "$(db "SELECT status FROM command WHERE name='PruefLangsam'")" "started"

for p in $(ps -eo pid,args | grep 'bin/worker' | grep -v grep | awk '{print $1}'); do
    kill -9 "$p" 2>/dev/null
done
sleep 2

pruefe "Nach dem Abschuss steht sie weiter auf gestartet" \
       "$(db "SELECT status FROM command WHERE name='PruefLangsam'")" "started"

# Die Aufgaben aus der Registry nehmen: so verhaelt es sich, wenn nach einem
# Absturz ein Auftrag in der Warteschlange liegt, dessen Aufgabe es nicht mehr
# gibt.
registry_saeubern

timeout 60 php bin/worker.php --once > /tmp/worker-3.log 2>&1

pruefe "Der offene Auftrag wurde erneut eingereiht" \
       "$(grep -c 'erneut eingereiht' /tmp/worker-3.log)" "1"
pruefe "Eine unbekannte Aufgabe legt den Worker nicht lahm" \
       "$(db "SELECT status FROM command WHERE name='PruefLangsam'")" "failed"
pruefe "Der Worker hat sich normal beendet" \
       "$(grep -c 'Worker beendet' /tmp/worker-3.log)" "1"

# --- 3  Die Datenbank faellt weg -------------------------------------------

echo
echo "== 3  Die Datenbank fällt kurz weg"

db "DELETE FROM command; DELETE FROM app_log;
    UPDATE scheduled_task SET enabled = 0;
    UPDATE scheduled_task SET enabled = 1, last_run = NULL, interval_minutes = 1 WHERE name = 'CheckHealth';"

setsid php bin/worker.php > /tmp/worker-4.log 2>&1 < /dev/null &
sleep 8

vorher=$(db "SELECT COUNT(*) FROM command WHERE status='completed'")
pruefe "Vor dem Ausfall wurde gearbeitet" "$([ "$vorher" -ge 1 ] && echo ja || echo nein)" "ja"

mysqladmin shutdown 2>/dev/null
sleep 12

lebt=$(ps -eo args | grep -c 'bin/worker.php')
pruefe "Der Worker überlebt den Ausfall" "$([ "$lebt" -gt 1 ] && echo ja || echo nein)" "ja"

setsid mysqld_safe > /tmp/mysql-restart.log 2>&1 < /dev/null &
sleep 15
sleep 60

nachher=$(db "SELECT COUNT(*) FROM command WHERE status='completed'")
pruefe "Nach der Rückkehr wird wieder gearbeitet" \
       "$([ "$nachher" -gt "$vorher" ] && echo ja || echo nein)" "ja"
pruefe "Die Rückkehr wurde vermerkt" \
       "$(grep -c 'Verbindung steht wieder' /tmp/worker-4.log)" "1"

# Waehrend des Ausfalls darf das Protokoll nicht volllaufen.
meldungen=$(grep -c 'Fehler in der Worker-Schleife' /tmp/worker-4.log)
pruefe "Das Protokoll läuft nicht voll" \
       "$([ "$meldungen" -le 6 ] && echo ja || echo "nein ($meldungen Meldungen)")" "ja"

for p in $(ps -eo pid,args | grep 'bin/worker' | grep -v grep | awk '{print $1}'); do
    kill -9 "$p" 2>/dev/null
done

echo
echo "== 4  Die Datenbank ist noch nicht nachgezogen"

# Ein Paketupdate hat zwei Schritte: erst die Dateien, dann die Datenbank.
# Dazwischen läuft der Worker schon mit dem neuen Code. Bis 0.8.18 arbeitete er
# dann sofort weiter, gegen Tabellen und Spalten, die es noch nicht gab.
stand=$(db "SELECT value FROM config WHERE name='schema_version'")
db "UPDATE scheduled_task SET enabled = 0;
    DELETE FROM command WHERE status IN ('queued', 'started');
    UPDATE config SET value = $((stand - 1)) WHERE name='schema_version';
    INSERT INTO command (name, status) VALUES ('Housekeeping', 'queued');"

timeout 60 php bin/worker.php --once > /tmp/worker-5.log 2>&1

pruefe "Der Worker fasst den Auftrag nicht an" \
       "$(db "SELECT status FROM command WHERE name='Housekeeping' ORDER BY id DESC LIMIT 1")" "queued"
pruefe "Und sagt, worauf er wartet" \
       "$(grep -c "Die Datenbank steht auf Schema $((stand - 1)), dieses Programm braucht $stand" /tmp/worker-5.log)" "1"

db "UPDATE config SET value = $stand WHERE name='schema_version'"

timeout 120 php bin/worker.php --once > /tmp/worker-6.log 2>&1

pruefe "Ist sie nachgezogen, arbeitet er ihn ab" \
       "$(db "SELECT status FROM command WHERE name='Housekeeping' ORDER BY id DESC LIMIT 1")" "completed"

# Nur in diese Richtung: eine Datenbank, die weiter ist, hält ihn nicht auf.
db "UPDATE config SET value = $((stand + 1)) WHERE name='schema_version';
    INSERT INTO command (name, status) VALUES ('Housekeeping', 'queued');"

timeout 120 php bin/worker.php --once > /tmp/worker-7.log 2>&1

pruefe "Eine Datenbank, die weiter ist, hält ihn nicht auf" \
       "$(db "SELECT status FROM command WHERE name='Housekeeping' ORDER BY id DESC LIMIT 1")" "completed"

db "UPDATE config SET value = $stand WHERE name='schema_version'"

db "UPDATE scheduled_task SET enabled = 1;
    UPDATE scheduled_task SET interval_minutes = 1 WHERE name IN ('CheckDownloads','ProcessImports','ReleasePending');
    UPDATE scheduled_task SET interval_minutes = 60 WHERE name = 'CheckHealth';"

echo
printf '%s bestanden, %s fehlgeschlagen\n' "$bestanden" "$gescheitert"
[ "$gescheitert" -eq 0 ]
