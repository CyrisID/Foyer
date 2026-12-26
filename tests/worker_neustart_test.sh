#!/bin/bash
# Ein Worker, der noch mit dem Code von vor einem Update laeuft.
#
# Der Fall ist alltaeglich: das Paket wird ueber die Systemseite eingespielt,
# der Dienst laeuft weiter. Er kennt neue Aufgaben dann nicht — und meldete
# bis 0.32.2 «Keine Klasse fuer 'X' hinterlegt», was die Suche in die falsche
# Richtung schickt.
#
# Aufruf: bash tests/worker_neustart_test.sh
set -u
cd "$(dirname "$0")/.."
ok=0; fehler=0
p() { if [ "$2" = "$3" ]; then printf '  %-54s ok\n' "$1"; ok=$((ok+1));
      else printf '  %-54s FEHLGESCHLAGEN (erwartet %s, war %s)\n' "$1" "$3" "$2"; fehler=$((fehler+1)); fi }

SICHERUNG=/tmp/registry-neustart.bak
VSICHERUNG=/tmp/version-neustart.bak
cp src/Task/Registry.php "$SICHERUNG"
cp src/Core/Version.php "$VSICHERUNG"
aufraeumen() {
    cp "$SICHERUNG" src/Task/Registry.php
    cp "$VSICHERUNG" src/Core/Version.php
    rm -f src/Task/Handler/ProbeMischTask.php var/paketupdate.lock
}
trap aufraeumen EXIT

mysql -e "DELETE FROM foyer.command;"

# Der Worker startet ohne die Aufgabe.
python3 - <<'PYTHON'
import pathlib
p = pathlib.Path('src/Task/Registry.php')
p.write_text(p.read_text().replace("        'RefreshMediaInfo' => RefreshMediaInfoTask::class,\n", ""))
PYTHON

timeout 45 php bin/worker.php > /tmp/worker-neustart.log 2>&1 &
W=$!
sleep 4

# «Das Update»: die Registry auf der Platte kennt sie wieder.
cp "$SICHERUNG" src/Task/Registry.php
sleep 1

ID=$(mysql -N -e "SELECT id FROM foyer.media_item WHERE media_type='movie' ORDER BY id LIMIT 1")
mysql -e "INSERT INTO foyer.command (name, body, priority, status, queued_at)
          VALUES ('RefreshMediaInfo', '{\"item_id\":$ID}', 1, 'queued', NOW());"
sleep 10
wait $W 2>/dev/null

p "Der Worker erkennt sich selbst als veraltet" \
  "$(grep -c 'neueren Fassung als der laufenden' /tmp/worker-neustart.log)" "1"
p "Und meldet nicht mehr «keine Klasse hinterlegt»" \
  "$(grep -c 'Unbekannte Aufgabe' /tmp/worker-neustart.log)" "0"
p "Er beendet sich für den Neustart" \
  "$(grep -cE 'INFO +worker +Worker beendet' /tmp/worker-neustart.log)" "1"
# Das Entscheidende: der Auftrag ist nicht verloren.
p "Der Auftrag steht wieder in der Warteschlange" \
  "$(mysql -N -e "SELECT status FROM foyer.command WHERE name='RefreshMediaInfo' ORDER BY id DESC LIMIT 1")" "queued"

# Der neu gestartete Dienst holt ihn nach.
timeout 25 php bin/worker.php --once > /tmp/worker-neustart2.log 2>&1
p "Nach dem Neustart wird er ausgeführt" \
  "$(mysql -N -e "SELECT status FROM foyer.command WHERE name='RefreshMediaInfo' ORDER BY id DESC LIMIT 1")" "completed"

# Eine wirklich unbekannte Aufgabe bleibt ein Fehler.
mysql -e "INSERT INTO foyer.command (name, priority, status, queued_at)
          VALUES ('GibtsGarNicht', 2, 'queued', NOW());"
timeout 25 php bin/worker.php --once > /tmp/worker-neustart3.log 2>&1
p "Eine wirklich unbekannte Aufgabe scheitert weiterhin" \
  "$(mysql -N -e "SELECT status FROM foyer.command WHERE name='GibtsGarNicht' ORDER BY id DESC LIMIT 1")" "failed"

mysql -e "DELETE FROM foyer.command WHERE name='GibtsGarNicht';"

# --- Eine neue Fassung auf der Platte, und eine bekannte Aufgabe ------------
#
# Nach dem Update auf 0.8.7 nahm der alte Worker noch einen Auftrag an: er sah
# nur alle dreissig Sekunden in die Versionsdatei. UpcomingReleases kam als neue
# Fassung von der Platte, der TmdbClient im Speicher war der alte, und jeder
# Termin scheiterte an «Call to undefined method TmdbClient::termine()».
echo
mysql -e "DELETE FROM foyer.command; UPDATE foyer.scheduled_task SET last_run = NOW();"
status() { mysql -N -e "SELECT status FROM foyer.command WHERE name='$1' ORDER BY id DESC LIMIT 1"; }

timeout 40 php bin/worker.php > /tmp/worker-fassung.log 2>&1 &
W=$!
sleep 4
sed -i "s/APP *= *'[^']*'/APP    = '9.9.9-probe'/" src/Core/Version.php
mysql -e "INSERT INTO foyer.command (name, body, priority, status, queued_at)
          VALUES ('RefreshMediaInfo', '{\"item_id\":$ID}', 1, 'queued', NOW());"
sleep 8
BEENDET=$(kill -0 $W 2>/dev/null && echo nein || echo ja)
kill $W 2>/dev/null; wait $W 2>/dev/null
cp "$VSICHERUNG" src/Core/Version.php

p "Neue Fassung auf der Platte: kein Auftrag mehr" "$(status RefreshMediaInfo)" "queued"
p "Der Worker beendet sich gleich, nicht nach dreißig Sekunden" "$BEENDET" "ja"

# --- Dieselbe Nummer, aber neu geschrieben ----------------------------------
#
# Ein Paket mit gleicher Versionsnummer tauscht trotzdem alle Dateien. Bis
# 0.8.12 sah der Worker nur auf die Nummer, lief mit den alten Klassen weiter
# und lud neue daneben, genau der Fehler von 0.8.7.
mysql -e "DELETE FROM foyer.command WHERE name='RefreshMediaInfo';"
timeout 40 php bin/worker.php > /tmp/worker-gleich.log 2>&1 &
W=$!
sleep 4
touch src/Core/Version.php
mysql -e "INSERT INTO foyer.command (name, body, priority, status, queued_at)
          VALUES ('RefreshMediaInfo', '{\"item_id\":$ID}', 1, 'queued', NOW());"
sleep 8
BEENDET=$(kill -0 $W 2>/dev/null && echo nein || echo ja)
kill $W 2>/dev/null; wait $W 2>/dev/null

p "Gleiche Nummer, neu geschrieben: kein Auftrag mehr" "$(status RefreshMediaInfo)" "queued"
p "Und der Worker beendet sich für den Neustart" "$BEENDET" "ja"
p "Mit Grund im Protokoll" "$(grep -c 'anderer Programmstand als der laufende' /tmp/worker-gleich.log)" "1"

# --- Waehrend ein Paketupdate die Dateien tauscht ---------------------------
touch var/paketupdate.lock
timeout 20 php bin/worker.php --once > /tmp/worker-sperre.log 2>&1
p "Während eines Paketupdates nimmt er nichts an" "$(status RefreshMediaInfo)" "queued"
p "Und sagt das" "$(grep -c 'Paketupdate tauscht gerade' /tmp/worker-sperre.log)" "1"

touch -d '15 minutes ago' var/paketupdate.lock
timeout 25 php bin/worker.php --once > /tmp/worker-sperre2.log 2>&1
p "Eine liegengebliebene Sperre hält ihn nicht auf" "$(status RefreshMediaInfo)" "completed"
rm -f var/paketupdate.lock

# --- Ein Programmfehler, weil alte und neue Klassen gemischt sind -----------
cat > src/Task/Handler/ProbeMischTask.php <<'PHP'
<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Task\AbstractTask;
use App\Task\TaskProgress;

/** Nur fuer tests/worker_neustart_test.sh: ein Update, das mitten in den Lauf faellt. */
final class ProbeMischTask extends AbstractTask
{
    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        if (!empty($body['umstellen'])) {
            $datei = dirname(__DIR__, 3) . '/src/Core/Version.php';
            file_put_contents($datei, (string) preg_replace(
                "/APP\\s*=\\s*'[^']+'/", "APP    = '9.9.9-probe'", (string) file_get_contents($datei)));
        }

        \App\Core\Version::gibtEsNicht();
    }
}
PHP
python3 - <<'PYTHON'
import pathlib
p = pathlib.Path('src/Task/Registry.php')
s = p.read_text()
s = s.replace("        'RefreshMediaInfo' => RefreshMediaInfoTask::class,\n",
              "        'RefreshMediaInfo' => RefreshMediaInfoTask::class,\n        'ProbeMisch' => \\App\\Task\\Handler\\ProbeMischTask::class,\n", 1)
p.write_text(s)
PYTHON

mysql -e "INSERT INTO foyer.command (name, body, priority, status, queued_at)
          VALUES ('ProbeMisch', '{\"umstellen\":true}', 1, 'queued', NOW());"
timeout 20 php bin/worker.php --once > /tmp/worker-misch.log 2>&1
cp "$VSICHERUNG" src/Core/Version.php
p "Programmfehler nach einem Update: zurückgestellt" "$(status ProbeMisch)" "queued"
p "Mit Grund im Protokoll" \
  "$(grep -c 'Code von vor dem Update geladen hatte' /tmp/worker-misch.log)" "1"
p "Und der Worker beendet sich für den Neustart" \
  "$(grep -cE 'INFO +worker +Worker beendet' /tmp/worker-misch.log)" "1"

# Ohne neue Fassung auf der Platte ist ein Programmfehler einfach ein Fehler.
mysql -e "DELETE FROM foyer.command WHERE name='ProbeMisch';
          INSERT INTO foyer.command (name, body, priority, status, queued_at)
          VALUES ('ProbeMisch', '{\"umstellen\":false}', 1, 'queued', NOW());"
timeout 20 php bin/worker.php --once > /tmp/worker-misch2.log 2>&1
p "Ohne Update bleibt ein Programmfehler ein Fehler" "$(status ProbeMisch)" "failed"
mysql -e "DELETE FROM foyer.command WHERE name='ProbeMisch';"

echo
printf '%d bestanden, %d fehlgeschlagen\n' "$ok" "$fehler"
[ "$fehler" -eq 0 ]
