<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Logger;
use App\Core\Migrator;
use App\Core\Version;
use App\Media\Umwandlung;
use App\Setup\PaketUpdater;
use App\Setup\Updater;
use App\Task\CommandQueue;
use App\Task\Registry;

/**
 * Systemseite: was läuft, was ist zuletzt schiefgegangen, und der Stand von
 * Schema und Programm.
 *
 * Bewusst nur Anzeige und wenige Knöpfe. Alles, was länger dauert, wird als
 * Auftrag eingereiht und vom Worker erledigt, nicht in der Anfrage selbst.
 */
final class SystemController extends AbstractController
{
    public function index(): string
    {
        $this->requireRole('admin');

        $wurzel   = dirname(__DIR__, 3);
        $updater  = new Updater($this->database, $wurzel);
        $migrator = new Migrator($this->database, $wurzel . '/db/migrations');

        $sicherungen = array_map(
            static fn (string $pfad): array => [
                'name'  => basename($pfad),
                'groesse' => (int) filesize($pfad),
                'zeit'  => date('d.m.Y H:i', (int) filemtime($pfad)),
            ],
            array_slice(array_reverse(glob($wurzel . '/var/backup/*.sql') ?: []), 0, 5)
        );

        // Die Sperrliste hatte bisher gar keine Oberflaeche: sie wuchs, und
        // niemand raeumte sie. Ein Release, das einmal gescheitert ist, bleibt
        // damit fuer immer gesperrt — auch wenn der Grund laengst weg ist,
        // etwa weil ein zweiter Newsserver die fehlenden Artikel jetzt hat.
        $gesperrt = $this->database->all(
            "SELECT b.*, i.title AS eintrag_titel
               FROM blocklist b
          LEFT JOIN media_item i ON i.id = b.item_id
           ORDER BY b.blocked_at DESC
              LIMIT 25"
        );

        return $this->render('settings/system.twig', [
            'gesperrt'      => $gesperrt,
            'gesperrt_alle' => (int) $this->database->scalar('SELECT COUNT(*) FROM blocklist'),
            'nav'     => 'system',
            'bereich' => 'system',

            'programm'   => ['installiert' => $updater->installedApp(), 'paket' => Version::APP],
            'schema'     => ['installiert' => $migrator->currentVersion(), 'paket' => $migrator->latestAvailable()],
            'update'     => $updater->updateAvailable(),
            'sicherungen' => $sicherungen,
            'paketupdate' => ($paket = new PaketUpdater($this->database, $wurzel))->voraussetzungen(),
            'hoechstgroesse' => $paket->hoechstgroesse(),
            'dienstkonto'    => $paket->dienstkonto(),
            'schema_offen' => $migrator->currentVersion() < $migrator->latestAvailable(),
            'zuletzt_eingespielt' => $this->config->setting('letztes_paketupdate'),
            'updatebericht'  => $this->config->setting('letzter_updatebericht'),

            'vorhanden' => Registry::manuell(),
            'gruppen'   => $this->aufgabenNachGruppe(),
            // Was fuer spaeter eingereiht ist, laeuft nicht: die Kachel sagte
            // sonst «läuft» fuer eine Suche, die erst in zwanzig Minuten dran
            // ist (siehe CommandQueue::spaeter()).
            'laufend' => $this->database->all(
                "SELECT * FROM command WHERE status IN ('queued', 'started') AND "
                . \App\Task\CommandQueue::AN_DER_REIHE . " ORDER BY queued_at"
            ),
            'spaeter' => $this->database->keyValue(
                "SELECT name, DATE_FORMAT(MIN(queued_at),
                               IF(DATE(MIN(queued_at)) = CURDATE(), '%H:%i', '%d.%m. %H:%i'))
                   FROM command WHERE status = 'queued' AND " . \App\Task\CommandQueue::ZURUECKGESTELLT . "
               GROUP BY name"
            ),
            'zuletzt' => $this->zuletzt(),
            'umwandlung'  => $this->umwandlung()->stand(),
            'aufbewahren' => Umwandlung::AUFBEWAHREN_TAGE,
            'zustand' => $this->database->all('SELECT * FROM health_check ORDER BY level, source'),
            'protokoll' => $this->database->all(
                'SELECT * FROM app_log ORDER BY logged_at DESC LIMIT 60'
            ),
            'logstufe' => $this->logstufe(),
            'umgebung' => [
                'php'      => PHP_VERSION,
                'datenbank' => (string) $this->database->scalar('SELECT VERSION()'),
                'zeitzone' => date_default_timezone_get(),
                'worker'   => $this->workerZustand(),
            ],
        ]);
    }

    /**
     * Wie weit die laufende Umwandlung ist. Die Systemseite fragt alle paar
     * Sekunden nach, solange eine laeuft.
     */
    public function umwandlungStand(): string
    {
        $this->requireRole('admin');

        foreach ($this->umwandlung()->stand()['auftraege'] as $auftrag) {
            if ($auftrag['status'] === 'laeuft') {
                return $this->json([
                    'id'          => (int) $auftrag['id'],
                    'anteil'      => $auftrag['anteil'],
                    'fortschritt' => $auftrag['fortschritt'],
                ]);
            }
        }

        return $this->json(['id' => null]);
    }

    /** Eine Umwandlung abbrechen; wartet sie nur, faellt sie weg. */
    public function umwandlungAbbrechen(array $params): string
    {
        $this->darfAendern('admin');

        return $this->umwandlung()->abbrechen((int) ($params['id'] ?? 0))
            ? $this->json(['status' => 'abgebrochen'])
            : $this->json(['error' => 'Diese Umwandlung läuft nicht mehr.'], 409);
    }

    /** Eine gescheiterte oder abgebrochene Umwandlung noch einmal versuchen. */
    public function umwandlungWiederholen(array $params): string
    {
        $this->darfAendern('admin');

        if (!$this->umwandlung()->wiederholen((int) ($params['id'] ?? 0))) {
            return $this->json(['error' => 'Diese Umwandlung ist weder gescheitert noch abgebrochen.'], 409);
        }

        (new CommandQueue($this->database))->push('ConvertVideos', [], 2, 'manual');

        return $this->json(['status' => 'eingereiht']);
    }

    /**
     * ffmpeg neu pruefen lassen, etwa nach einem neuen Build oder Treiber.
     * Das macht der Worker: gefragt werden muss im Dienst, nicht im Webserver.
     */
    public function umwandlungPruefen(): string
    {
        $this->darfAendern('admin');

        $auftrag = (new CommandQueue($this->database))->push('ConvertVideos', ['pruefen' => true], 1, 'manual');

        return $this->json(['status' => 'eingereiht', 'auftrag' => $auftrag]);
    }

    private function umwandlung(): Umwandlung
    {
        return new Umwandlung($this->database, $this->config, new Logger($this->database, 'system', false),
            dirname(__DIR__, 3));
    }

    /**
     * Die Sperrliste leeren.
     *
     * Ein gesperrtes Release bleibt sonst fuer immer gesperrt — auch wenn der
     * Grund weg ist. Nach einer Aenderung an den Newsservern oder an den
     * Einstellungen von NZBGet lohnt der Neuanfang: was vorher unrettbar war,
     * kann jetzt gehen.
     */
    public function sperrlisteLeeren(): string
    {
        $this->darfAendern('admin');

        $anzahl = (int) $this->database->scalar('SELECT COUNT(*) FROM blocklist');

        $this->database->execute('DELETE FROM blocklist');

        (new \App\Core\Logger($this->database, 'system', false))->info(sprintf(
            'Sperrliste geleert: %d %s wieder zugelassen.',
            $anzahl,
            $anzahl === 1 ? 'Release' : 'Releases'
        ));

        return $this->json(['status' => 'geleert', 'anzahl' => $anzahl]);
    }

    /**
     * Das Protokoll leeren.
     *
     * Sichtbar sind nur sechzig Zeilen; nach einer langen Fehlersuche steht da
     * lauter Vergangenheit, und das Neue findet man nicht mehr. Aufgeraeumt
     * wird sonst nur nach Tagen, und so lange will niemand warten.
     *
     * Eine Zeile bleibt stehen: dass geleert wurde und von wem. Ein Protokoll,
     * das ohne Erklaerung leer ist, wirft beim naechsten Blick genau die Frage
     * auf, die es beantworten soll.
     */
    public function protokollLeeren(): string
    {
        $this->darfAendern('admin');

        $zeilen = (int) $this->database->scalar('SELECT COUNT(*) FROM app_log');

        $this->database->execute('DELETE FROM app_log');

        (new \App\Core\Logger($this->database, 'system', false))->info(sprintf(
            'Protokoll geleert von %s: %d %s entfernt.',
            (string) ($this->auth->user()['username'] ?? 'unbekannt'),
            $zeilen,
            $zeilen === 1 ? 'Zeile' : 'Zeilen'
        ));

        return $this->json(['status' => 'geleert', 'zeilen' => $zeilen]);
    }

    /**
     * Die eingestellte Protokollstufe, fuer die Anzeige neben dem Protokoll.
     *
     * Ohne sie sucht man nach Zeilen, die gar nicht geschrieben werden.
     *
     * @return array{name: string, text: string}
     */
    private function logstufe(): array
    {
        return match ((string) ($this->config->setting('log_level') ?: 'ausfuehrlich')) {
            'betrieb' => ['name' => 'Betrieb',
                          'text' => 'nur Fehler und Warnungen.'],
            'debug'   => ['name' => 'Debug',
                          'text' => 'jede Abfrage samt Antwort. Für den Dauerbetrieb zu viel.'],
            default   => ['name' => 'Ausführlich',
                          'text' => 'dazu, was Foyer getan hat.'],
        };
    }

    /**
     * Schritt 1: das hochgeladene Paket einspielen.
     *
     * Hier werden ausschliesslich Dateien getauscht. Die Schemamigration
     * gehoert in eine eigene, spaetere Anfrage — siehe PaketUpdater.
     */
    public function paketEinspielen(): string
    {
        $this->darfAendern('admin');

        $wurzel  = dirname(__DIR__, 3);
        $updater = new PaketUpdater($this->database, $wurzel);
        $datei   = $_FILES['paket'] ?? null;

        // Reisst die Anfrage post_max_size, leert PHP $_FILES **ohne**
        // Fehlercode. Ohne diese Unterscheidung stuende hier «nichts
        // ausgewaehlt», obwohl sehr wohl etwas ausgewaehlt war — und man
        // suchte den Fehler beim Browser statt in der php.ini.
        $angekuendigt = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

        if ($datei === null && $angekuendigt > $updater->hoechstgroesse()) {
            return $this->json(['error' => sprintf(
                'Das Paket ist %s gross, PHP nimmt hier höchstens %s entgegen. '
                . 'In der php.ini upload_max_filesize und post_max_size heraufsetzen '
                . 'und den Anwendungspool durchstarten.',
                $this->lesbar($angekuendigt),
                $this->lesbar($updater->hoechstgroesse())
            )], 422);
        }

        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->json(['error' => $this->uploadFehler((int) ($datei['error'] ?? UPLOAD_ERR_NO_FILE))], 422);
        }

        // Der Ablageordner von PHP wird nach der Anfrage geraeumt; waehrend des
        // Einspielens muss die Datei aber stabil liegen.
        $ablage = $wurzel . '/var/' . uniqid('paket-', true) . '.zip';

        if (!@move_uploaded_file((string) $datei['tmp_name'], $ablage)
            && !@rename((string) $datei['tmp_name'], $ablage)) {
            return $this->json(['error' => 'Die hochgeladene Datei liess sich nicht ablegen.'], 500);
        }

        $meldungen = [];
        $protokoll = new \App\Core\Logger($this->database, 'update', false);

        try {
            $bericht = $updater->einspielen(
                $ablage,
                static function (string $meldung) use (&$meldungen): void { $meldungen[] = $meldung; }
            );
        } catch (\Throwable $problem) {
            @unlink($ablage);
            $protokoll->error('Paketupdate abgebrochen: ' . $problem->getMessage());

            return $this->json(['error' => $problem->getMessage(), 'schritte' => $meldungen], 422);
        }

        @unlink($ablage);

        $this->config->saveSetting('letztes_paketupdate', sprintf(
            '%s → %s am %s', $bericht['von'], $bericht['nach'], date('d.m.Y H:i')
        ));

        // Den ganzen Bericht aufheben, nicht nur die Kopfzeile. Er stand
        // bisher allein im Browser und war nach dem Neuladen weg — genau dann,
        // wenn man ihn braucht, um zu belegen, was passiert ist.
        $this->config->saveSetting('letzter_updatebericht', implode("\n", [
            sprintf('Paketupdate %s → %s am %s', $bericht['von'], $bericht['nach'], date('d.m.Y H:i:s')),
            // $meldungen enthaelt die Bilanz bereits — der Updater meldet sie
            // selbst als letzten Schritt. Hier stand sie ein zweites Mal.
            ...array_map(static fn (string $z): string => '  ' . $z, $meldungen),
            '  Unangetastet: ' . implode(', ', $bericht['geschont']),
            '  Rückweg: ' . basename($bericht['sicherung_dateien'])
                . ' und ' . basename((string) $bericht['sicherung_db']),
            $bericht['opcache'] ? '' : '  Achtung: der kompilierte Zwischenspeicher liess sich nicht verwerfen.',
        ]));

        $protokoll->info(sprintf(
            'Paket %s eingespielt: %d ersetzt, %d neu, %d entfernt.',
            $bericht['nach'], $bericht['ersetzt'], $bericht['neu'], $bericht['geloescht']
        ));

        return $this->json([
            'status'    => 'eingespielt',
            'schritte'  => $meldungen,
            'von'       => $bericht['von'],
            'nach'      => $bericht['nach'],
            'ersetzt'   => $bericht['ersetzt'],
            'neu'       => $bericht['neu'],
            'geloescht' => $bericht['geloescht'],
            'geschont'  => $bericht['geschont'],
            'sicherung_db'      => basename((string) $bericht['sicherung_db']),
            'sicherung_dateien' => basename($bericht['sicherung_dateien']),
        ]);
    }

    /**
     * Schritt 2: die Datenbank nachziehen.
     *
     * Eine eigene Anfrage, damit die Migrationen mit den Klassen der *neuen*
     * Fassung laufen. Auch einzeln aufrufbar, wenn jemand die Dateien von Hand
     * getauscht hat.
     */
    public function schemaNachziehen(): string
    {
        $this->darfAendern('admin');

        $wurzel    = dirname(__DIR__, 3);
        $meldungen = [];

        // Zweiter Riegel gegen den kompilierten Zwischenspeicher: die Version
        // wird aus der Datei auf der Platte gelesen und mit der geladenen
        // Konstanten verglichen. Weichen sie ab, liefert PHP noch den alten
        // Stand — dann wuerde der Nachzug die alte Nummer eintragen und die
        // Systemseite meldete für immer ein Update, das gerade lief.
        $aufDerPlatte = $this->versionAusDatei($wurzel . '/src/Core/Version.php');

        if ($aufDerPlatte !== null && $aufDerPlatte !== Version::APP) {
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            return $this->json(['error' => sprintf(
                'Auf der Platte liegt %s, geladen ist noch %s. Der kompilierte Zwischenspeicher '
                . 'von PHP ist noch nicht nachgezogen. Der Zwischenspeicher wurde eben verworfen — '
                . 'einmal neu laden und «Datenbank nachziehen» drücken.',
                $aufDerPlatte,
                Version::APP
            ), 'schritte' => $meldungen], 409);
        }

        try {
            $bericht = (new Updater($this->database, $wurzel))->run(
                static function (string $meldung) use (&$meldungen): void { $meldungen[] = $meldung; }
            );
        } catch (\Throwable $problem) {
            return $this->json(['error' => $problem->getMessage(), 'schritte' => $meldungen], 500);
        }

        // Startet der Worker-Dienst noch dasselbe PHP? Nach einem PHP-Update
        // in einen neuen Ordner zeigt er sonst ins Leere (siehe WorkerDienst).
        $dienst = (new \App\Setup\WorkerDienst())->pruefe();

        if ($dienst !== null && !$dienst['ok']) {
            (new \App\Core\Logger($this->database, 'update', false))->warn($dienst['text']);
        }

        $this->config->saveSetting('letzter_updatebericht', trim(implode("\n", [
            (string) $this->config->setting('letzter_updatebericht', ''),
            sprintf('Datenbank nachgezogen am %s', date('d.m.Y H:i:s')),
            ...array_map(static fn (string $z): string => '  ' . $z, $meldungen),
            sprintf('  Schema %d → %d, Programmversion %s eingetragen.',
                $bericht['from'], $bericht['to'], Version::APP),
            // Die Befehle in der Meldung stehen je auf einer Zeile; eingerückt
            // bleiben sie im Bericht als Teil dieser Meldung erkennbar.
            $dienst === null ? '' : '  ' . ($dienst['ok'] ? '' : 'Achtung: ') . str_replace("\n", "\n    ", $dienst['text']),
        ])));

        return $this->json([
            'status'      => 'migriert',
            'schritte'    => $meldungen,
            'version'     => Version::APP,
            'von'         => $bericht['from'],
            'nach'        => $bericht['to'],
            'migrationen' => $bericht['migrations'],
            'dienst'      => $dienst,
        ]);
    }

    /** Die Versionsnummer, wie sie in der Datei steht — nicht wie sie geladen ist. */
    private function versionAusDatei(string $pfad): ?string
    {
        if (!is_file($pfad)) {
            return null;
        }

        $inhalt = (string) @file_get_contents($pfad);

        return preg_match("/APP\s*=\s*'([^']+)'/", $inhalt, $treffer) === 1 ? $treffer[1] : null;
    }

    private function lesbar(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : round($bytes / 1024) . ' KB';
    }

    private function uploadFehler(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                'Die Datei ist grösser als erlaubt. In der php.ini stehen upload_max_filesize (%s) '
                . 'und post_max_size (%s); beide müssen über der Paketgrösse liegen.',
                ini_get('upload_max_filesize') ?: '?', ini_get('post_max_size') ?: '?'
            ),
            UPLOAD_ERR_PARTIAL    => 'Die Datei kam nur teilweise an. Noch einmal versuchen.',
            UPLOAD_ERR_NO_FILE    => 'Es wurde keine Datei ausgewählt.',
            UPLOAD_ERR_NO_TMP_DIR => 'PHP hat keinen Ordner für hochgeladene Dateien. In der php.ini upload_tmp_dir setzen.',
            UPLOAD_ERR_CANT_WRITE => 'PHP konnte die hochgeladene Datei nicht ablegen. Schreibrecht auf upload_tmp_dir prüfen.',
            default               => 'Der Upload ist fehlgeschlagen (Code ' . $code . ').',
        };
    }

    /**
     * Die Aufgaben, wie die Systemseite sie zeigt: nach Zweck gruppiert.
     *
     * Ausgangspunkt ist die Registry, nicht scheduled_task. Die Tabelle kennt
     * nur, was einen Zeitplan hat — eine Aufgabe, die man ausschliesslich von
     * Hand anstoesst, stand dort nie und war deshalb auf der Seite unsichtbar.
     * Der Zeitplan wird dazugeholt, wo es einen gibt.
     *
     * @return list<array<string, mixed>>
     */
    private function aufgabenNachGruppe(): array
    {
        $geplant = [];

        foreach ($this->database->all('SELECT * FROM scheduled_task') as $zeile) {
            $geplant[(string) $zeile['name']] = $zeile;
        }

        $gruppen = [];

        foreach (Registry::uebersicht() as $gruppe) {
            $kacheln = [];

            foreach ($gruppe['aufgaben'] as $name) {
                $plan = $geplant[$name] ?? null;

                $kacheln[] = [
                    'name'      => $name,
                    'titel'     => Registry::klarname($name),
                    'takt'      => $plan === null
                        ? null
                        : (int) $plan['interval_minutes'],
                    'zuletzt'   => $plan['last_run'] ?? null,
                    'dauer'     => $plan['last_duration_ms'] ?? null,
                ];
            }

            // Innerhalb einer Gruppe nach Takt, das von Hand Angestossene
            // zuletzt: es ist das, wonach man sucht, wenn man etwas vorhat.
            usort($kacheln, static fn (array $a, array $b): int
                => [$a['takt'] === null, $a['takt'] ?? 0] <=> [$b['takt'] === null, $b['takt'] ?? 0]);

            $gruppen[] = [
                'titel'      => $gruppe['titel'],
                'erklaerung' => $gruppe['erklaerung'],
                'kacheln'    => $kacheln,
            ];
        }

        return $gruppen;
    }

    /**
     * Die zwölf zuletzt beendeten Aufträge.
     *
     * Bisher ein ORDER BY ueber alle Zeilen ausser den laufenden — bei
     * sechzigtausend Zeilen ein voller Durchlauf samt Sortierung, 17 ms auf
     * jeder Systemseite. Je Zustand die neuesten zwoelf ueber den Index
     * (status, ended_at) und daraus die zwoelf neuesten: unter einer
     * Millisekunde. Der Index muss genannt werden: bei «completed» trifft die
     * Bedingung fast jede Zeile, und ohne den Hinweis waehlt MariaDB den
     * vollen Durchlauf.
     *
     * @return list<array<string, mixed>>
     */
    private function zuletzt(): array
    {
        $teil = static fn (string $status): string =>
            "(SELECT * FROM command FORCE INDEX (ix_command_aufraeumen)
               WHERE status = '$status' ORDER BY ended_at DESC, id DESC LIMIT 12)";

        return $this->database->all(
            $teil('completed') . ' UNION ALL ' . $teil('failed') . ' UNION ALL ' . $teil('aborted')
            . ' ORDER BY ended_at DESC, id DESC LIMIT 12'
        );
    }

    /** Läuft der Hintergrunddienst? Erkennbar am jüngsten Auftrag. */
    private function workerZustand(): string
    {
        $letzter = $this->queue->zuletztTaetig();

        if ($letzter === null) {
            return 'noch nie tätig gewesen';
        }

        $minuten = (int) round(\App\Core\Uhr::vergangenSeit($letzter) / 60);

        return match (true) {
            $minuten < 5  => 'läuft',
            $minuten < 60 => "zuletzt vor $minuten Minuten tätig",
            default       => 'seit über einer Stunde still, läuft der Dienst?',
        };
    }
}
