<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\HttpClient;
use App\Core\Logger;
use App\Download\DownloadClientFactory;
use App\Indexer\NewznabClient;
use App\Media\Ffprobe;
use App\Media\Umwandlung;
use App\Indexer\BekannteIndexer;
use App\Metadata\MetadataFactory;
use App\Task\CommandQueue;
use App\Web\Preferences;

/**
 * Einstellungen. Jeder Bereich hat eine Ansicht und einen Schreibweg; die
 * Verbindungstests laufen über eigene Endpunkte und geben JSON zurück, damit
 * die Seite dabei stehenbleiben kann.
 *
 * Die Darstellung darf jeder für sich ändern, alles Übrige nur ein
 * Administrator.
 *
 * Ein Muster zieht sich durch: ein leer gelassenes Geheimnis bedeutet
 * "unverändert lassen". Sonst müsste die Seite Schlüssel und Kennwörter im
 * Klartext zurückschicken, nur damit ein Formular sie unverändert wieder
 * einreichen kann.
 */
final class SettingsController extends AbstractController
{

    // --- Darstellung (für alle) --------------------------------------------

    public function appearance(): string
    {
        return $this->render('settings/appearance.twig', [
            'nav'     => 'settings',
            'bereich' => 'darstellung',
            'saved'   => $this->param('gespeichert') !== '',
        ]);
    }

    // --- Formate ------------------------------------------------------------

    /**
     * Was die Qualitaetsstufe nicht sagt.
     *
     * Ein Format ist eine Handvoll Begriffe und ein Name dafuer; ein Profil
     * sagt, was ihm das wert ist. Die Summe entscheidet zwischen zwei
     * Fassungen derselben Stufe — und mit einer Untergrenze am Profil auch
     * darueber, ob eine ueberhaupt in Frage kommt.
     */
    public function formate(): string
    {
        $this->requireRole('admin');

        $profile = $this->database->all('SELECT id, name, min_format_score FROM quality_profile ORDER BY name');
        $punkte  = [];

        foreach ($this->database->all('SELECT * FROM profile_format_score') as $zeile) {
            $punkte[(int) $zeile['format_id']][(int) $zeile['profile_id']] = (int) $zeile['score'];
        }

        $formate = [];

        foreach ($this->database->all('SELECT * FROM custom_format ORDER BY name') as $zeile) {
            $spezifikation = json_decode((string) $zeile['specifications'], true) ?: [];

            $formate[] = [
                'id'       => (int) $zeile['id'],
                'name'     => (string) $zeile['name'],
                'begriffe' => implode(', ', $spezifikation['begriffe'] ?? []),
                'negiert'  => (bool) ($spezifikation['negiert'] ?? false),
                'punkte'   => $punkte[(int) $zeile['id']] ?? [],
            ];
        }

        return $this->render('settings/formats.twig', [
            'nav'     => 'settings',
            'bereich' => 'formate',
            'formate' => $formate,
            'profile' => $profile,
            'saved'   => $this->param('gespeichert') !== '',
            // Die Meldung kam bisher nie an: saveFormat() schickte sie mit,
            // und weder diese Methode noch die Vorlage nahm sie auf. Ein
            // Speichern ohne Namen sah deshalb aus, als sei nichts passiert.
            'fehler'  => $this->param('fehler'),
        ]);
    }

    public function saveFormat(): string
    {
        $this->darfAendern('admin');

        $name = trim($this->param('name'));

        // Begriffe durch Komma getrennt. Bewusst keine regulaeren Ausdruecke:
        // ein falsch gesetzter Ausdruck faellt niemandem auf — er passt
        // einfach nie mehr, und die Bewertung ist still kaputt.
        $begriffe = array_values(array_filter(array_map(
            static fn (string $b): string => mb_strtolower(trim($b)),
            explode(',', $this->param('begriffe'))
        )));

        if ($name === '' || $begriffe === []) {
            return $this->redirect('/einstellungen/formate?fehler='
                . urlencode('Ein Format braucht einen Namen und mindestens einen Begriff.'));
        }

        $daten = [
            'name'           => $name,
            'specifications' => json_encode(
                ['begriffe' => $begriffe, 'negiert' => $this->param('negiert') !== ''],
                JSON_UNESCAPED_UNICODE
            ),
        ];

        $id = (int) $this->param('id');

        // Der Name ist eindeutig. Ohne diese Nachfrage endete ein zweites
        // Format desselben Namens am Schluessel der Tabelle, als Fehlerseite.
        if ($this->database->scalar(
            'SELECT id FROM custom_format WHERE name = ? AND id <> ?', [$name, $id]
        ) !== null) {
            return $this->redirect('/einstellungen/formate?fehler='
                . urlencode("Ein Format mit dem Namen $name gibt es schon."));
        }

        if ($id > 0) {
            $this->database->update('custom_format', $daten, 'id = ?', [$id]);
        } else {
            $id = $this->database->insert('custom_format', $daten);
        }

        // Die Punkte je Profil kommen im selben Formular mit.
        foreach ($this->database->all('SELECT id FROM quality_profile') as $profil) {
            $profilId = (int) $profil['id'];
            $wert     = (int) $this->param('punkte_' . $profilId);

            if ($wert === 0) {
                $this->database->execute(
                    'DELETE FROM profile_format_score WHERE profile_id = ? AND format_id = ?',
                    [$profilId, $id]
                );

                continue;
            }

            $this->database->execute(
                'INSERT INTO profile_format_score (profile_id, format_id, score) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE score = VALUES(score)',
                [$profilId, $id, $wert]
            );
        }

        return $this->redirect('/einstellungen/formate?gespeichert=1');
    }

    /** @param array<string, string> $params */
    public function deleteFormat(array $params): string
    {
        $this->darfAendern('admin');

        // Die Punkte gehen per Fremdschluessel mit.
        $this->database->execute('DELETE FROM custom_format WHERE id = ?', [(int) $params['id']]);

        return $this->json(['status' => 'geloescht']);
    }

    // --- Sicherheit ---------------------------------------------------------

    /**
     * Wo laeuft etwas unverschluesselt?
     *
     * Die Frage laesst sich nicht an einer Stelle beantworten, weil die Daten
     * ueber mehrere Strecken laufen: vom Browser zu Foyer, von Foyer zu den
     * Indexern, von Foyer zum Download-Client — und vom Client zum Newsserver.
     * Die letzte ist die laengste und die einzige, ueber die der eigentliche
     * Inhalt geht; sie ist deshalb auch die, die am meisten zaehlt, und
     * ausgerechnet die kann Foyer nicht selbst sehen. Also wird der Client
     * gefragt.
     *
     * Geprueft wird, was eingerichtet ist, nicht was theoretisch ginge: eine
     * Adresse mit https ist verschluesselt, eine mit http nicht.
     */
    public function sicherheit(): string
    {
        // Hier stehen Adressen und Zustaende der ganzen Anlage. Das geht
        // niemanden an ausser den Verwalter.
        $this->requireRole('admin');

        $befunde = [
            ...$this->sicherheitFoyer(),
            ...$this->sicherheitIndexer(),
            ...$this->sicherheitClients(),
            ...$this->sicherheitQuellen(),
        ];

        return $this->render('settings/security.twig', [
            'nav'     => 'settings',
            'bereich' => 'sicherheit',
            'befunde' => $befunde,
            // Nur was wirklich offen ist. Ein Hinweis — unverschluesselt, aber
            // auf demselben Rechner — ist kein Punkt auf einer Liste, den man
            // abarbeiten muesste.
            'offen'   => count(array_filter(
                $befunde,
                static fn (array $b): bool => $b['stufe'] === 'warn'
            )),
        ]);
    }

    /**
     * Der Weg vom Browser zu Foyer.
     *
     * @return list<array{bereich: string, name: string, stufe: string, text: string}>
     */
    private function sicherheitFoyer(): array
    {
        // Dieselbe Pruefung wie ueberall sonst. Hier stand eine eigene, und
        // die hielt «HTTPS=off» fuer verschluesselt: IIS setzt den Wert bei
        // jeder unverschluesselten Anfrage, die Seite meldete dann ausgerechnet
        // hier «Du bist über HTTPS verbunden».
        $https = \App\Web\Anfrage::istGesichert();

        $befunde = [[
            'bereich' => 'Foyer',
            'name'    => 'Diese Sitzung',
            'stufe'   => $https ? 'ok' : 'warn',
            'text'    => $https
                ? 'Du bist über HTTPS verbunden.'
                : 'Diese Seite läuft über HTTP. Im Heimnetz ist das vertretbar; '
                  . 'sobald Foyer von aussen erreichbar ist, gehört ein Zertifikat davor.',
        ]];

        // Der Sitzungskeks.
        //
        // Gefragt wird, was Foyer setzt — nicht, was PHP fuer seine eigene
        // Sitzung voreingestellt hat. Foyer fuehrt die Sitzung in der Tabelle
        // app_session und setzt den Keks selbst; die PHP-Voreinstellung sagt
        // darueber nichts. Genau das hat diese Pruefung anfangs falsch
        // gemeldet: eine Warnung fuer etwas, das laengst richtig war.
        $kekse = [];

        foreach ([
            'Sitzung'     => 'src/Web/Auth.php',
            'CSRF-Merkmal' => 'src/Web/Csrf.php',
            'Darstellung'  => 'src/Web/Preferences.php',
        ] as $zweck => $datei) {
            $quelle = (string) @file_get_contents(dirname(__DIR__, 3) . '/' . $datei);
            $kekse[$zweck] = str_contains($quelle, "'secure'   => ")
                || str_contains($quelle, "'secure' => ");
        }

        $offen = array_keys(array_filter($kekse, static fn (bool $ok): bool => !$ok));

        $befunde[] = [
            'bereich' => 'Foyer',
            'name'    => 'Kekse',
            'stufe'   => $offen === [] ? 'ok' : ($https ? 'warn' : 'hinweis'),
            // Bis 0.8.20 stand hier, auch der CSRF-Keks trage «httponly». Er
            // traegt es nicht (Csrf.php), und es braechte bei ihm nichts.
            'text'    => $offen === []
                ? 'Alle drei tragen «secure», sobald die Verbindung verschlüsselt ist, '
                  . 'dazu «samesite=Lax»; der Sitzungskeks zusätzlich «httponly». Der CSRF-Keks '
                  . 'braucht es nicht: sein Wert steht ohnehin in jeder Seite.'
                : 'Ohne «secure»-Merkmal: ' . implode(', ', $offen)
                  . '. Über HTTPS reicht sonst ein einziger Aufruf über HTTP, um sie mitzulesen.',
        ];

        return $befunde;
    }

    /**
     * @return list<array{bereich: string, name: string, stufe: string, text: string}>
     */
    private function sicherheitIndexer(): array
    {
        $befunde = [];

        foreach ($this->database->all('SELECT name, settings FROM indexer ORDER BY name') as $zeile) {
            $einstellungen = json_decode((string) $zeile['settings'], true) ?: [];
            $adresse       = (string) ($einstellungen['url'] ?? '');
            $sicher        = str_starts_with(mb_strtolower($adresse), 'https://');

            $befunde[] = [
                'bereich' => 'Indexer',
                'name'    => (string) $zeile['name'],
                'stufe'   => $sicher ? 'ok' : 'warn',
                'text'    => $sicher
                    ? 'Abfragen laufen über HTTPS.'
                    : sprintf('Adresse ohne HTTPS (%s). Der API-Schlüssel geht bei jeder Abfrage '
                        . 'im Klartext mit; nahezu jeder Indexer beherrscht HTTPS.', $adresse ?: 'keine'),
            ];
        }

        return $befunde;
    }

    /**
     * Der Client selbst — und was er ueber seine Newsserver sagt.
     *
     * @return list<array{bereich: string, name: string, stufe: string, text: string}>
     */
    private function sicherheitClients(): array
    {
        $befunde = [];
        $factory = new \App\Download\DownloadClientFactory(new \App\Core\HttpClient());

        foreach ($this->database->all(
            'SELECT * FROM download_client WHERE enabled = 1 ORDER BY name'
        ) as $zeile) {
            $einstellungen = json_decode((string) $zeile['settings'], true) ?: [];
            $ssl           = (bool) ($einstellungen['use_ssl'] ?? false)
                || str_starts_with(mb_strtolower((string) ($einstellungen['url'] ?? '')), 'https://');
            $host          = (string) ($einstellungen['host'] ?? $einstellungen['url'] ?? '');
            $lokal         = str_contains($host, '127.0.0.1') || str_contains($host, 'localhost');

            $befunde[] = [
                'bereich' => 'Download',
                'name'    => sprintf('Foyer → %s', $zeile['name']),
                'stufe'   => $ssl ? 'ok' : ($lokal ? 'hinweis' : 'warn'),
                'text'    => match (true) {
                    $ssl   => 'Foyer spricht verschlüsselt mit dem Client.',
                    $lokal => 'Unverschlüsselt, aber auf demselben Rechner — die Verbindung '
                              . 'verlässt die Maschine nicht.',
                    default => 'Unverschlüsselt und über das Netz. Hier gehen Zugangsdaten mit.',
                },
            ];

            // Und die Strecke, die Foyer nicht sehen kann: vom Client zum
            // Newsserver. Ueber die laeuft der eigentliche Inhalt.
            try {
                foreach ($factory->create($zeile)->verbindungen() as $verbindung) {
                    $befunde[] = [
                        'bereich' => (string) $zeile['name'],
                        'name'    => $verbindung['name'],
                        // Die Bewertung kommt vom Client: nur er weiss, ob eine
                        // unverschluesselte Strecke ueberhaupt eine ist.
                        'stufe'   => $verbindung['stufe'],
                        'text'    => $verbindung['hinweis'],
                    ];
                }
            } catch (\Throwable $problem) {
                $befunde[] = [
                    'bereich' => (string) $zeile['name'],
                    'name'    => 'Newsserver',
                    'stufe'   => 'hinweis',
                    'text'    => 'Nicht zu erfahren: ' . $problem->getMessage(),
                ];
            }
        }

        return $befunde;
    }

    /**
     * Metadatenquellen und Plex.
     *
     * @return list<array{bereich: string, name: string, stufe: string, text: string}>
     */
    private function sicherheitQuellen(): array
    {
        $befunde = [[
            'bereich' => 'Metadaten',
            'name'    => 'TMDB und OMDb',
            'stufe'   => 'ok',
            'text'    => 'Beide Adressen stehen fest im Quelltext und beginnen mit https.',
        ]];

        $plex = (string) $this->config->setting('plex_url', '');

        if ($plex !== '') {
            $sicher = str_starts_with(mb_strtolower($plex), 'https://');
            $lokal  = str_contains($plex, '127.0.0.1') || str_contains($plex, '192.168.')
                || str_contains($plex, 'localhost');

            $befunde[] = [
                'bereich' => 'Plex',
                'name'    => 'Verbindung zum Server',
                'stufe'   => $sicher ? 'ok' : ($lokal ? 'hinweis' : 'warn'),
                'text'    => match (true) {
                    $sicher => 'Läuft über HTTPS.',
                    $lokal  => 'Unverschlüsselt, aber im eigenen Netz.',
                    default => 'Unverschlüsselt und über das Netz — hier geht das Plex-Merkmal mit.',
                },
            ];
        }

        return $befunde;
    }

    public function saveAppearance(): string
    {
        $this->requireCsrf();

        (new Preferences($this->database))->save((int) $this->auth->user()['id'], [
            'theme'  => $this->param('theme', 'auto'),
            'banner' => $this->param('banner') !== '',
            'view'   => $this->param('view', 'list'),
            'leiste_eingeklappt' => $this->param('leiste_eingeklappt') !== '',
        ]);

        return $this->redirect('/einstellungen/darstellung?gespeichert=1');
    }

    /**
     * Merkt, ob die Navigation eingeklappt ist.
     *
     * Kommt vom Pfeil in der Navigation, nebenher und ohne Neuladen. Am Konto
     * statt im Browser, damit es an jedem Gerät gilt — wie das Farbschema.
     */
    public function saveLeiste(): string
    {
        $this->requireCsrf();

        $zu = in_array($this->param('eingeklappt'), ['1', 'true'], true);

        (new Preferences($this->database))->merke((int) $this->auth->user()['id'], 'leiste_eingeklappt', $zu);

        return $this->json(['eingeklappt' => $zu]);
    }

    // --- Allgemein ----------------------------------------------------------
    //
    // Bis 0.8.38 stand hier auch, was jetzt eigene Reiter hat: Metadaten,
    // Kalender und Umwandlung. Jeder Reiter speichert nur seine eigenen Felder
    // und Schalter. Ein Schalter, der gar nicht im Formular steht, darf nicht
    // als «aus» gelten, sonst schaltete das Speichern eines Reiters still ab,
    // was auf einem anderen eingeschaltet wurde.

    public function general(): string
    {
        $this->requireRole('admin');

        return $this->render('settings/general.twig', [
            'nav'     => 'settings',
            'bereich' => 'allgemein',
            'saved'   => $this->param('gespeichert') !== '',
            'werte'   => $this->database->keyValue('SELECT name, value FROM config'),
        ]);
    }

    public function saveGeneral(): string
    {
        $this->darfAendern('admin');

        $this->speichereFelder([
            'instance_name', 'recycle_bin_path', 'recycle_bin_days',
            'minimum_age_minutes', 'retention_days', 'import_extra_files', 'log_level',
        ]);

        // Der Logger merkt sich die Schwelle je Ablauf, sonst laege bei jeder
        // Protokollzeile eine Abfrage dazwischen. Nach dem Speichern muss sie
        // deshalb ausdruecklich nachgezogen werden — sonst wirkt die neue
        // Stufe erst beim naechsten Aufruf.
        if (array_key_exists('log_level', $_POST)) {
            Logger::setzeSchwelle($this->param('log_level'));
        }

        $this->speichereSchalter(['rss_sync_enabled']);

        return $this->redirect('/einstellungen/allgemein?gespeichert=1');
    }

    // --- Metadaten ----------------------------------------------------------

    public function metadata(): string
    {
        $this->requireRole('admin');

        return $this->render('settings/metadata.twig', [
            'nav'     => 'settings',
            'bereich' => 'metadaten',
            'saved'   => $this->param('gespeichert') !== '',
            'werte'   => $this->database->keyValue('SELECT name, value FROM config'),
            'quellen' => MetadataFactory::uebersicht(),
        ]);
    }

    public function saveMetadata(): string
    {
        $this->darfAendern('admin');

        $this->speichereFelder([
            'metadata_provider_movie', 'metadata_provider_series',
            'metadata_fallback_movie', 'metadata_fallback_series', 'metadata_language',
        ]);

        // Leer gelassene Schluessel bedeuten unveraendert.
        foreach (['tmdb_api_key', 'omdb_api_key'] as $geheim) {
            if ($this->param($geheim) !== '') {
                $this->config->saveSetting($geheim, $this->param($geheim));
            }
        }

        return $this->redirect('/einstellungen/metadaten?gespeichert=1');
    }

    // --- Kalender -----------------------------------------------------------

    public function calendar(): string
    {
        $this->requireRole('admin');

        return $this->render('settings/calendar.twig', [
            'nav'     => 'settings',
            'bereich' => 'kalender',
            'saved'   => $this->param('gespeichert') !== '',
            'werte'   => $this->database->keyValue('SELECT name, value FROM config'),
        ]);
    }

    public function saveCalendar(): string
    {
        $this->darfAendern('admin');

        $this->speichereFelder([
            'kalender_region', 'kalender_tage', 'kalender_je_monat', 'kalender_beliebtheit', 'kalender_bewertung',
        ]);

        // Bis 0.8.38 Auswahllisten mit ja und nein, jetzt Schalter. Gespeichert
        // wird wie vorher 1 oder 0.
        $this->speichereSchalter(['kalender_filmtermine', 'kalender_serienstarts']);

        return $this->redirect('/einstellungen/kalender?gespeichert=1');
    }

    // --- Umwandlung ---------------------------------------------------------

    public function conversion(): string
    {
        $this->requireRole('admin');

        return $this->render('settings/conversion.twig', [
            'nav'         => 'settings',
            'bereich'     => 'umwandlung',
            'saved'       => $this->param('gespeichert') !== '',
            'werte'       => $this->database->keyValue('SELECT name, value FROM config'),
            'aufbewahren' => Umwandlung::AUFBEWAHREN_TAGE,
        ]);
    }

    public function saveConversion(): string
    {
        $this->darfAendern('admin');

        $this->speichereFelder(['ffprobe_path']);

        $umwandelnVorher  = $this->config->settingBool(Umwandlung::SCHALTER);
        $aufraeumenVorher = $this->config->settingBool(Umwandlung::SPUREN_SCHALTER);

        $this->speichereSchalter([Umwandlung::SCHALTER, Umwandlung::SPUREN_SCHALTER]);

        // Gerade eingeschaltet: vormerken und anfangen, nicht erst beim
        // naechsten stuendlichen Lauf.
        if ((!$umwandelnVorher && $this->param(Umwandlung::SCHALTER) !== '')
            || (!$aufraeumenVorher && $this->param(Umwandlung::SPUREN_SCHALTER) !== '')) {
            (new CommandQueue($this->database))->push('ConvertVideos', [], 2, 'manual');
        }

        return $this->redirect('/einstellungen/umwandlung?gespeichert=1');
    }

    /**
     * Schreibt Felder eines Formulars, aber nur die, die auch geschickt wurden.
     *
     * Ein leeres Textfeld kommt als leere Zeichenkette an und soll die
     * Einstellung auch leeren; ein Feld, das gar nicht im Formular stand, darf
     * sie dagegen nicht ueberschreiben. Sonst loescht ein Formular, dem ein
     * Feld fehlt, still eine Einstellung, die woanders gesetzt wurde.
     *
     * @param list<string> $namen
     */
    private function speichereFelder(array $namen): void
    {
        foreach ($namen as $name) {
            if (!array_key_exists($name, $_POST)) {
                continue;
            }

            $this->config->saveSetting($name, $this->param($name));
        }
    }

    /**
     * Schalter eines Formulars. Ein nicht angehakter kommt gar nicht an und
     * heisst deshalb aus, also nur die Schalter nennen, die auf dem Reiter
     * auch stehen.
     *
     * @param list<string> $namen
     */
    private function speichereSchalter(array $namen): void
    {
        foreach ($namen as $name) {
            $this->config->saveSetting($name, $this->param($name) !== '' ? '1' : '0');
        }
    }

    public function testFfprobe(): string
    {
        $this->darfAendern('admin');

        $befund = ($this->param('ffprobe_path') !== ''
            ? new Ffprobe(dirname(__DIR__, 3), $this->param('ffprobe_path'))
            : Ffprobe::nachEinstellung(dirname(__DIR__, 3), $this->config)
        )->pruefe();

        return $this->json(['ok' => $befund['ok'], 'message' => $befund['meldung']]);
    }

    // --- Medien: Wurzelordner und Benennung --------------------------------

    public function media(): string
    {
        $this->requireRole('admin');

        $ordner = $this->database->all('SELECT * FROM root_folder ORDER BY id');

        foreach ($ordner as $index => $eintrag) {
            $pfad = (string) $eintrag['path'];

            $ordner[$index]['erreichbar']   = is_dir($pfad);
            $ordner[$index]['beschreibbar'] = is_dir($pfad) && is_writable($pfad);
            $ordner[$index]['frei']         = is_dir($pfad) ? (int) @disk_free_space($pfad) : 0;
            $ordner[$index]['eintraege']    = (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_item WHERE root_folder_id = ?',
                [(int) $eintrag['id']]
            );
        }

        return $this->render('settings/media.twig', [
            'nav'       => 'settings',
            'bereich'   => 'medien',
            'saved'     => $this->param('gespeichert') !== '',
            'fehler'    => $this->param('fehler'),
            'ordner'    => $ordner,
            'benennung' => $this->database->one('SELECT * FROM naming_config WHERE id = 1'),
            'kennwoerter' => (string) $this->config->setting('unpack_passwords', ''),
            'unrar'       => (string) $this->config->setting('unrar_path', ''),
            'unrar_gefunden' => \App\Library\Entpacker::finde(''),
            'auto_resume' => (string) $this->config->setting('auto_resume_client', '1') === '1',
        ]);
    }

    public function addRootFolder(): string
    {
        $this->darfAendern('admin');

        $pfad = rtrim($this->param('path'), '/\\');

        if ($pfad === '') {
            return $this->fehler('/einstellungen/medien', 'Der Pfad fehlt.');
        }

        if (!is_dir($pfad)) {
            return $this->fehler('/einstellungen/medien',
                "Den Ordner $pfad gibt es nicht oder er ist von hier aus nicht erreichbar.");
        }

        if (!is_writable($pfad)) {
            return $this->fehler('/einstellungen/medien',
                "In $pfad darf nicht geschrieben werden. Ohne Schreibrecht lässt sich nichts importieren.");
        }

        // Derselbe Ordner ein zweites Mal endete am eindeutigen Schluessel der
        // Tabelle, als Fehlerseite statt als Hinweis.
        foreach ($this->database->all('SELECT path FROM root_folder') as $vorhanden) {
            if (\App\Library\MediaRepository::gleicherPfad((string) $vorhanden['path'], $pfad)) {
                return $this->fehler('/einstellungen/medien', "Den Ordner $pfad gibt es hier schon.");
            }
        }

        $this->database->insert('root_folder', [
            'path'       => $pfad,
            'media_type' => in_array($this->param('media_type'), ['movie', 'series', 'both'], true)
                ? $this->param('media_type') : 'both',
        ]);

        return $this->redirect('/einstellungen/medien?gespeichert=1');
    }

    public function deleteRootFolder(array $params): string
    {
        $this->darfAendern('admin');

        $id = (int) $params['id'];

        $verwendet = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_item WHERE root_folder_id = ?',
            [$id]
        );

        if ($verwendet > 0) {
            return $this->json([
                'error' => "An diesem Ordner hängen noch $verwendet Einträge.",
            ], 409);
        }

        $this->database->execute('DELETE FROM root_folder WHERE id = ?', [$id]);

        return $this->json(['status' => 'geloescht']);
    }

    public function saveNaming(): string
    {
        $this->darfAendern('admin');

        $this->database->update('naming_config', [
            'rename_files'           => $this->param('rename_files') !== '' ? 1 : 0,
            'replace_illegal_chars'  => $this->param('replace_illegal_chars') !== '' ? 1 : 0,
            'colon_replacement'      => $this->param('colon_replacement', ' -'),
            'movie_format'           => $this->param('movie_format'),
            'movie_folder_format'    => $this->param('movie_folder_format'),
            'episode_format'         => $this->param('episode_format'),
            'series_folder_format'   => $this->param('series_folder_format'),
            'season_folder_format'   => $this->param('season_folder_format'),
            'specials_folder_format' => $this->param('specials_folder_format'),
        ], 'id = 1');

        return $this->redirect('/einstellungen/medien?gespeichert=1');
    }

    // --- Indexer ------------------------------------------------------------

    public function indexers(): string
    {
        $this->requireRole('admin');

        $liste = $this->database->all('SELECT * FROM indexer ORDER BY priority, id');

        // Wie viele Anfragen heute schon hinausgingen. «Zu viele Anfragen» kam
        // bisher als Ueberraschung; wer die Zahl sieht, kann sein Kontingent
        // einschaetzen — und es unten eintragen.
        $zaehler = new \App\Indexer\Anfragezaehler($this->database);

        foreach ($liste as $index => $eintrag) {
            $liste[$index]['settings'] = json_decode((string) $eintrag['settings'], true) ?: [];
            // Rollierend, so wie die Anbieter rechnen: jede Anfrage wird 24
            // Stunden nach sich selbst wieder frei.
            $liste[$index]['abfragen'] = $zaehler->stand((int) $eintrag['id']);
            $liste[$index]['zugriffe'] = $zaehler->stand(
                (int) $eintrag['id'],
                \App\Indexer\Anfragezaehler::ZUGRIFF
            );
        }

        return $this->render('settings/indexers.twig', [
            'nav'      => 'settings',
            'bereich'  => 'indexer',
            'saved'    => $this->param('gespeichert') !== '',
            'indexer'  => $liste,
            'bekannte' => BekannteIndexer::alle(),
        ]);
    }

    public function saveIndexer(): string
    {
        $this->darfAendern('admin');

        $id         = (int) $this->param('id');
        $schluessel = $this->param('api_key') ?: $this->altesGeheimnis('indexer', $id, 'api_key');

        $daten = [
            // Wer speichert, hat meist den Schluessel erneuert: sofort wieder fragen.
            'disabled_till'             => null,
            'name'                      => $this->param('name'),
            'implementation'            => 'newznab',
            'enable_rss'                => $this->param('enable_rss') !== '' ? 1 : 0,
            'enable_auto_search'        => $this->param('enable_auto_search') !== '' ? 1 : 0,
            'enable_interactive_search' => 1,
            // Leer heisst jeweils: keine eigene Grenze, es entscheidet der
            // Anbieter.
            'api_limit'                 => $this->param('api_limit') === ''
                ? null
                : max(1, (int) $this->param('api_limit')),
            'grab_limit'                => $this->param('grab_limit') === ''
                ? null
                : max(1, (int) $this->param('grab_limit')),
            'rss_interval_minutes'      => $this->param('rss_interval_minutes') === ''
                ? null
                : max(1, (int) $this->param('rss_interval_minutes')),
            'priority'                  => max(1, min(50, (int) $this->param('priority', '25'))),
            'settings'                  => json_encode(array_filter([
                'url'     => rtrim($this->param('url'), '/'),
                'api_key' => $schluessel,
                // Das Tempolimit des Anbieters. Leer heisst: ohne Bremse —
                // wer keine Grenze kennt, soll keine erfinden. Deshalb faellt
                // der Schluessel dann ganz weg statt auf 0 zu stehen.
                'requests_per_second' => $this->param('requests_per_second') === ''
                    ? null
                    : max(0.1, (float) str_replace(',', '.', $this->param('requests_per_second'))),
            ], static fn ($v): bool => $v !== null), JSON_UNESCAPED_SLASHES),
        ];

        return $this->schreibe('indexer', $id, $daten, '/einstellungen/indexer');
    }

    public function deleteIndexer(array $params): string
    {
        $this->darfAendern('admin');

        $this->database->execute('DELETE FROM indexer WHERE id = ?', [(int) $params['id']]);

        return $this->json(['status' => 'geloescht']);
    }

    public function testIndexer(): string
    {
        $this->darfAendern('admin');

        $id         = (int) $this->param('id');
        $schluessel = $this->param('api_key') ?: $this->altesGeheimnis('indexer', $id, 'api_key');

        try {
            $meldung = (new NewznabClient(new HttpClient(), new Logger($this->database, 'settings')))
                ->testConnection([
                    'id'       => 0,
                    'name'     => $this->param('name', 'Test'),
                    'settings' => ['url' => rtrim($this->param('url'), '/'), 'api_key' => $schluessel],
                ]);

            return $this->json(['ok' => true, 'message' => $meldung]);
        } catch (\Throwable $fehler) {
            return $this->json(['ok' => false, 'message' => $fehler->getMessage()]);
        }
    }

    // --- Download-Clients ---------------------------------------------------

    public function clients(): string
    {
        $this->requireRole('admin');

        $liste = $this->database->all('SELECT * FROM download_client ORDER BY priority, id');

        foreach ($liste as $index => $eintrag) {
            $liste[$index]['settings'] = json_decode((string) $eintrag['settings'], true) ?: [];
        }

        return $this->render('settings/clients.twig', [
            'nav'     => 'settings',
            'bereich' => 'clients',
            'saved'   => $this->param('gespeichert') !== '',
            'clients' => $liste,
        ]);
    }

    public function saveClient(): string
    {
        $this->darfAendern('admin');

        $id  = (int) $this->param('id');
        $art = in_array($this->param('implementation'), ['sabnzbd', 'nzbget'], true)
            ? $this->param('implementation') : 'sabnzbd';

        $daten = [
            'name'             => $this->param('name'),
            'implementation'   => $art,
            'enabled'          => $this->param('enabled') !== '' ? 1 : 0,
            'priority'         => max(1, min(50, (int) $this->param('priority', '1'))),
            'remove_completed' => $this->param('remove_completed') !== '' ? 1 : 0,
            'remove_failed'    => $this->param('remove_failed') !== '' ? 1 : 0,
            'settings'         => json_encode($this->clientEinstellungen($id), JSON_UNESCAPED_SLASHES),
        ];

        return $this->schreibe('download_client', $id, $daten, '/einstellungen/clients');
    }

    public function deleteClient(array $params): string
    {
        $this->darfAendern('admin');

        $id = (int) $params['id'];

        $laufend = (int) $this->database->scalar(
            "SELECT COUNT(*) FROM queue_item WHERE download_client_id = ? AND status NOT IN ('imported', 'failed')",
            [$id]
        );

        if ($laufend > 0) {
            return $this->json(['error' => "Über diesen Client laufen noch $laufend Aufträge."], 409);
        }

        $this->database->execute('DELETE FROM download_client WHERE id = ?', [$id]);

        return $this->json(['status' => 'geloescht']);
    }

    public function testClient(): string
    {
        $this->darfAendern('admin');

        try {
            $client = (new DownloadClientFactory(new HttpClient()))->create([
                'implementation' => $this->param('implementation', 'sabnzbd'),
                'settings'       => json_encode($this->clientEinstellungen((int) $this->param('id'))),
            ]);

            return $this->json(['ok' => true, 'message' => $client->test()]);
        } catch (\Throwable $fehler) {
            return $this->json(['ok' => false, 'message' => $fehler->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function clientEinstellungen(int $id): array
    {
        return [
            'host'            => $this->param('host', '127.0.0.1'),
            'port'            => (int) $this->param('port', '8080'),
            'use_ssl'         => $this->param('use_ssl') !== '',
            'url_base'        => $this->param('url_base'),
            'api_key'         => $this->param('api_key') ?: $this->altesGeheimnis('download_client', $id, 'api_key'),
            'username'        => $this->param('username'),
            'password'        => ($_POST['password'] ?? '') !== ''
                ? (string) $_POST['password']
                : $this->altesGeheimnis('download_client', $id, 'password'),
            'movie_category'  => $this->param('movie_category', 'filme'),
            'series_category' => $this->param('series_category', 'serien'),
        ];
    }

    // --- Qualitätsprofile ---------------------------------------------------

    public function profiles(): string
    {
        $this->requireRole('admin');

        $profile = $this->database->all('SELECT * FROM quality_profile ORDER BY id');

        foreach ($profile as $index => $profil) {
            $erlaubt = [];

            foreach (json_decode((string) $profil['items'], true) ?: [] as $eintrag) {
                if (($eintrag['allowed'] ?? false) === true) {
                    $erlaubt[] = (int) $eintrag['quality_id'];
                }
            }

            $profile[$index]['erlaubt'] = $erlaubt;
            $profile[$index]['benutzt'] = (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_item WHERE quality_profile_id = ?',
                [(int) $profil['id']]
            );
        }

        return $this->render('settings/profiles.twig', [
            'nav'         => 'settings',
            'bereich'     => 'profile',
            'saved'       => $this->param('gespeichert') !== '',
            'fehler'      => $this->param('fehler'),
            'profile'     => $profile,
            'qualitaeten' => $this->database->all('SELECT * FROM quality_definition ORDER BY `rank` DESC'),
            'verzoegerung' => $this->database->one(
                'SELECT * FROM delay_profile ORDER BY `order` ASC LIMIT 1'
            ),
        ]);
    }

    /**
     * Den Anfragezaehler eines Indexers zuruecksetzen.
     *
     * Er bildet nach, was der Anbieter zaehlt, und kann daneben liegen — etwa
     * wenn Versuche mitgezaehlt wurden, die dort gar nicht ankamen. Dann
     * blockiert Foyer sich selbst, und ohne diesen Weg 24 Stunden lang. Das
     * Konto beim Anbieter ist die Wahrheit; hier steht nur eine Schaetzung.
     *
     * @param array<string, string> $params
     */
    public function zaehlerZuruecksetzen(array $params): string
    {
        $this->darfAendern('admin');

        $id = (int) $params['id'];

        $this->database->execute('DELETE FROM indexer_usage WHERE indexer_id = ?', [$id]);

        /*
         * Die Stilllegung gehoert dazu.
         *
         * Es sind zwei getrennte Dinge — der Zaehler bildet nach, was der
         * Anbieter zaehlt, die Stilllegung ist eine Ruhepause nach einer
         * Absage —, aber beides ist Foyers eigene Buchfuehrung, und von
         * aussen bedeutet beides dasselbe: dieser Indexer wird gerade nicht
         * benutzt.
         *
         * Vorher raeumte der Knopf nur den Zaehler weg. Wer «stillgelegt bis
         * 01:48» las und den einzigen Knopf daneben druckte, sah danach
         * unveraendert «stillgelegt bis 01:48» — ohne Erklaerung, warum
         * nichts passiert ist.
         */
        $stillgelegt = $this->database->scalar(
            'SELECT disabled_till FROM indexer WHERE id = ? AND disabled_till > NOW()',
            [$id]
        );

        if ($stillgelegt !== null) {
            $this->database->execute(
                'UPDATE indexer SET disabled_till = NULL WHERE id = ?',
                [$id]
            );
        }

        return $this->json([
            'status'    => 'zurückgesetzt',
            'aufgehoben' => $stillgelegt !== null,
        ]);
    }

    /**
     * Die Kennwortliste fuer verschluesselte Archive.
     *
     * Manche Releases liegen in einem kennwortgeschuetzten RAR, und das
     * Kennwort ist dabei kein Geheimnis — es steht offen dabei, nur an
     * wechselnden Stellen. Steht es weder in der NZB-Datei noch im Namen, hilft
     * nur Probieren; die Liste sagt, was probiert werden darf.
     */
    public function saveKennwoerter(): string
    {
        $this->darfAendern('admin');

        // Gespeichert wird der Wortlaut, nicht die zerlegte Liste: wer sie
        // spaeter wieder aufmacht, soll seine Kommentare wiederfinden.
        $this->config->saveSetting('unpack_passwords', $this->param('kennwoerter'));
        $this->config->saveSetting('unrar_path', trim($this->param('unrar_path')));
        $this->config->saveSetting(
            'auto_resume_client',
            $this->param('auto_resume') !== '' ? '1' : '0'
        );

        return $this->redirect('/einstellungen/medien?gespeichert=1');
    }

    /**
     * Die Wartezeit vor dem Zugriff.
     *
     * Der Mechanismus dahinter gibt es seit dem Grundschema, einstellen liess
     * er sich nie. Sinn der Sache: nach dem ersten brauchbaren Treffer kurz
     * warten, ob noch eine bessere Fassung erscheint, statt die erstbeste zu
     * nehmen. Beim Usenet lohnt das, weil dieselbe Sache oft innerhalb einer
     * Stunde in mehreren Fassungen auftaucht.
     */
    public function saveVerzoegerung(): string
    {
        $this->darfAendern('admin');

        $minuten = max(0, min(1440, (int) $this->param('usenet_delay')));

        $vorhanden = $this->database->one('SELECT id FROM delay_profile ORDER BY `order` ASC LIMIT 1');

        $werte = [
            'usenet_delay'              => $minuten,
            'bypass_if_highest_quality' => $this->param('bypass') !== '' ? 1 : 0,
        ];

        if ($vorhanden === null) {
            $this->database->insert('delay_profile', $werte + ['order' => 1]);
        } else {
            $this->database->update('delay_profile', $werte, 'id = ?', [(int) $vorhanden['id']]);
        }

        return $this->redirect('/einstellungen/profile?gespeichert=1');
    }

    public function saveProfile(): string
    {
        $this->darfAendern('admin');

        $erlaubt = array_map('intval', (array) ($_POST['qualitaeten'] ?? []));

        if ($erlaubt === []) {
            return $this->fehler('/einstellungen/profile', 'Ein Profil braucht mindestens eine Qualität.');
        }

        // In Rangfolge bringen, damit die gespeicherte Reihenfolge zur Anzeige passt.
        $raenge = $this->database->keyValue('SELECT quality_id, `rank` FROM quality_definition');
        usort($erlaubt, static fn (int $a, int $b): int => ((int) $raenge[$a]) <=> ((int) $raenge[$b]));

        // Die Wunschqualität muss im Profil erlaubt sein, sonst ist sie nie
        // erreichbar und es wird endlos weitergesucht.
        $cutoff = (int) $this->param('cutoff_quality_id');

        if (!in_array($cutoff, $erlaubt, true)) {
            $cutoff = (int) end($erlaubt);
        }

        $daten = [
            'name'              => $this->param('name'),
            'cutoff_quality_id' => $cutoff,
            'upgrade_allowed'   => $this->param('upgrade_allowed') !== '' ? 1 : 0,
            'min_format_score'  => (int) $this->param('min_format_score'),
            'multi_gilt'        => $this->param('multi_gilt') !== '' ? 1 : 0,
            // Sprachen normiert ablegen: «DE, Deutsch , en» wird zu «de,en».
            'languages'         => implode(',', \App\Parser\Sprache::ausEingabe($this->param('languages'))),
            'language_required' => $this->param('language_required') !== '' ? 1 : 0,
            'items'             => json_encode(array_map(
                static fn (int $qid): array => ['quality_id' => $qid, 'allowed' => true],
                $erlaubt
            )),
        ];

        $id = (int) $this->param('id');

        return $this->schreibe('quality_profile', $id, $daten, '/einstellungen/profile');
    }

    public function deleteProfile(array $params): string
    {
        $this->darfAendern('admin');

        $id = (int) $params['id'];

        $benutzt = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM media_item WHERE quality_profile_id = ?',
            [$id]
        );

        if ((int) $this->database->scalar('SELECT COUNT(*) FROM quality_profile') <= 1) {
            return $this->json(['error' => 'Das letzte Profil lässt sich nicht entfernen.'], 409);
        }

        // Ein benutztes Profil war bisher gar nicht loeschbar: die Antwort
        // nannte die Zahl der Eintraege und das war es. Wer sein Profil
        // ersetzt hatte — etwa durch eines mit Rueckfall —, musste jeden
        // Eintrag von Hand umstellen, bevor er das alte loswurde. Deshalb
        // nimmt das Loeschen jetzt ein Ersatzprofil entgegen und zieht die
        // Eintraege mit.
        $ersatz = (int) $this->param('ersatz_id');

        if ($benutzt > 0 && $ersatz === 0) {
            return $this->json([
                'error'   => "Dieses Profil benutzen noch $benutzt Einträge. "
                    . 'Wähle daneben aus, welches Profil sie bekommen sollen.',
                'benutzt' => $benutzt,
            ], 409);
        }

        if ($ersatz !== 0) {
            if ($ersatz === $id) {
                return $this->json(['error' => 'Das Ersatzprofil kann nicht das zu löschende sein.'], 422);
            }

            if ($this->database->one('SELECT id FROM quality_profile WHERE id = ?', [$ersatz]) === null) {
                return $this->json(['error' => 'Das Ersatzprofil gibt es nicht.'], 422);
            }

            $this->database->execute(
                'UPDATE media_item SET quality_profile_id = ? WHERE quality_profile_id = ?',
                [$ersatz, $id]
            );
        }

        $name = (string) $this->database->scalar('SELECT name FROM quality_profile WHERE id = ?', [$id]);

        $this->database->execute('DELETE FROM quality_profile WHERE id = ?', [$id]);

        if ($benutzt > 0) {
            (new \App\Core\Logger($this->database, 'einstellungen', false))->info(sprintf(
                'Profil «%s» entfernt, %d %s auf «%s» umgestellt.',
                $name,
                $benutzt,
                $benutzt === 1 ? 'Eintrag' : 'Einträge',
                (string) $this->database->scalar('SELECT name FROM quality_profile WHERE id = ?', [$ersatz])
            ));
        }

        return $this->json(['status' => 'geloescht', 'uebernommen' => $benutzt]);
    }

    // --- Benutzer -----------------------------------------------------------

    public function users(): string
    {
        $this->requireRole('admin');

        return $this->render('settings/users.twig', [
            'nav'      => 'settings',
            'bereich'  => 'benutzer',
            'saved'    => $this->param('gespeichert') !== '',
            'fehler'   => $this->param('fehler'),
            // Nur, was die Seite zeigt und das Formular braucht. Hier stand
            // u.*, und die Vorlage gibt jede Zeile als JSON an «Bearbeiten»:
            // damit standen Kennwort-Hashes und das Plex-Merkmal im Quelltext.
            'benutzer' => $this->database->all(
                'SELECT u.id, u.username, u.display_name, u.role, u.request_limit,
                        u.auto_approve, u.last_login,
                        (SELECT COUNT(*) FROM request r WHERE r.requested_by = u.id) AS antraege
                   FROM app_user u ORDER BY FIELD(u.role, ?, ?, ?), u.username',
                ['admin', 'manager', 'requester']
            ),
        ]);
    }

    public function saveUser(): string
    {
        $this->darfAendern('admin');

        $id       = (int) $this->param('id');
        $name     = $this->param('username');
        $kennwort = (string) ($_POST['password'] ?? '');

        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $name)) {
            return $this->fehler('/einstellungen/benutzer',
                'Der Benutzername darf Buchstaben, Ziffern, Punkt, Strich und Unterstrich enthalten.');
        }

        if (($id === 0 || $kennwort !== '') && strlen($kennwort) < 10) {
            return $this->fehler('/einstellungen/benutzer',
                'Das Kennwort braucht mindestens zehn Zeichen.');
        }

        $rolle = in_array($this->param('role'), ['admin', 'manager', 'requester'], true)
            ? $this->param('role') : 'requester';

        // Der letzte Administrator darf sich die Rechte nicht selbst nehmen,
        // sonst kommt niemand mehr an die Einstellungen.
        if ($id > 0 && $rolle !== 'admin' && $this->istLetzterAdmin($id)) {
            return $this->fehler('/einstellungen/benutzer',
                'Das ist der letzte Administrator. Ernenne erst einen zweiten.');
        }

        $grenze = $this->param('request_limit');

        $daten = [
            'username'      => $name,
            'display_name'  => $this->param('display_name') ?: $name,
            'role'          => $rolle,
            'request_limit' => $grenze === '' ? null : max(0, (int) $grenze),
            'auto_approve'  => $this->param('auto_approve') !== '' ? 1 : 0,
        ];

        if ($kennwort !== '') {
            $daten['password_hash'] = password_hash($kennwort, PASSWORD_DEFAULT);
        }

        $antwort = $this->schreibe('app_user', $id, $daten, '/einstellungen/benutzer');

        // Ein Kennwortwechsel beendet die uebrigen Sitzungen des Kontos.
        //
        // Sonst waere er wirkungslos gegen den Fall, fuer den man ihn macht:
        // wer sich mit dem alten Kennwort angemeldet hat, bliebe dreissig Tage
        // lang drin. Die eigene Sitzung bleibt, sonst wuerfe es einen bei jeder
        // Aenderung selbst hinaus.
        if ($kennwort !== '' && $id > 0) {
            $eigene = $this->auth->sitzungsmerkmal();

            $this->database->execute(
                'DELETE FROM app_session WHERE user_id = ? AND token <> ?',
                [$id, $eigene ?? '']
            );

            (new \App\Core\Logger($this->database, 'anmeldung', false))->info(sprintf(
                'Kennwort für Benutzer %d geändert, andere Sitzungen beendet.',
                $id
            ));
        }

        return $antwort;
    }

    /**
     * Legt ein Profil an, das eine hohe Qualitaet will und notfalls eine
     * niedrigere nimmt.
     *
     * Das ist die haeufigste Erwartung ueberhaupt — «ich will UHD, aber wenn
     * es keins gibt, nimm 1080p» — und sie fuehrt regelmaessig zu zwei
     * Profilen, zwischen denen man dann eine Rangfolge sucht. Die braucht es
     * nicht: EIN Profil, das beide Bereiche erlaubt und die Wunschqualitaet
     * auf die obere setzt, tut genau das. Foyer holt, was da ist, merkt sich
     * «noch nicht die Wunschqualitaet» und wertet spaeter auf.
     *
     * Neun Haekchen von Hand zu setzen ist fehleranfaellig, deshalb dieser Weg.
     */
    public function profilMitRueckfall(): string
    {
        $this->darfAendern('admin');

        $bis = (int) $this->param('cutoff_quality_id');
        $ab  = (int) $this->param('min_quality_id');

        // Nach «rank» sortiert, nicht nach der Kennung: die Kennungen sind
        // historisch gewachsen und sagen nichts ueber die Guete.
        $stufen = $this->database->all(
            'SELECT quality_id, title, rank FROM quality_definition ORDER BY rank'
        );

        $raenge = [];

        foreach ($stufen as $stufe) {
            $raenge[(int) $stufe['quality_id']] = (int) $stufe['rank'];
        }

        if (!isset($raenge[$ab], $raenge[$bis]) || $raenge[$ab] > $raenge[$bis]) {
            return $this->json([
                'error' => 'Die untere Stufe muss unter der Wunschqualität liegen.',
            ], 422);
        }

        $items = [];

        foreach ($stufen as $stufe) {
            $id = (int) $stufe['quality_id'];

            $items[] = [
                'quality_id' => $id,
                'allowed'    => $raenge[$id] >= $raenge[$ab] && $raenge[$id] <= $raenge[$bis],
            ];
        }

        $name = sprintf('%s, notfalls %s',
            $this->titelVon($stufen, $bis), $this->titelVon($stufen, $ab));

        // Dasselbe Paar ein zweites Mal: der Name ist eindeutig, und ohne
        // diese Nachfrage endete der zweite Versuch als Fehlerseite.
        if ($this->database->scalar('SELECT id FROM quality_profile WHERE name = ?', [$name]) !== null) {
            return $this->json(['error' => "Das Profil «{$name}» gibt es schon."], 409);
        }

        $id = $this->database->insert('quality_profile', [
            'name'              => $name,
            'cutoff_quality_id' => $bis,
            // Ohne Aufwertung bliebe es bei der ersten gefundenen Fassung —
            // dann waere der ganze Rueckfall sinnlos.
            'upgrade_allowed'   => 1,
            'items'             => json_encode($items, JSON_UNESCAPED_UNICODE),
        ]);

        (new \App\Core\Logger($this->database, 'einstellungen', false))->info(sprintf(
            'Profil «%s» angelegt: %d Stufen erlaubt, Wunschqualität %s.',
            $name,
            count(array_filter($items, static fn (array $x): bool => $x['allowed'])),
            $this->titelVon($stufen, $bis)
        ));

        return $this->json(['status' => 'angelegt', 'id' => $id, 'name' => $name], 201);
    }

    /** @param list<array<string, mixed>> $stufen */
    private function titelVon(array $stufen, int $id): string
    {
        foreach ($stufen as $stufe) {
            if ((int) $stufe['quality_id'] === $id) {
                return (string) $stufe['title'];
            }
        }

        return 'unbekannt';
    }

    public function deleteUser(array $params): string
    {
        $this->darfAendern('admin');

        $id = (int) $params['id'];

        if ($id === (int) $this->auth->user()['id']) {
            return $this->json(['error' => 'Dich selbst kannst du nicht entfernen.'], 409);
        }

        if ($this->istLetzterAdmin($id)) {
            return $this->json(['error' => 'Das ist der letzte Administrator.'], 409);
        }

        // Anträge bleiben erhalten, sonst verschwände die Vorgeschichte. Sie
        // hängen an einem Fremdschlüssel, deshalb geht das Konto nur weg,
        // solange nichts daran hängt.
        $antraege = (int) $this->database->scalar(
            'SELECT COUNT(*) FROM request WHERE requested_by = ?',
            [$id]
        );

        if ($antraege > 0) {
            return $this->json([
                'error' => "An diesem Konto hängen noch $antraege Anträge. "
                    . 'Setze die Rolle stattdessen auf Antragsteller.',
            ], 409);
        }

        $this->database->execute('DELETE FROM app_user WHERE id = ?', [$id]);

        return $this->json(['status' => 'geloescht']);
    }

    /**
     * Prueft eine Metadatenquelle. Welche, sagt der Parameter; so laesst sich
     * ein Schluessel pruefen, bevor er gespeichert wird.
     */
    public function testMetadata(): string
    {
        $this->darfAendern('admin');

        $quelle = $this->param('quelle', 'omdb');

        // Geprüft wird, was im Formular steht: ein neu eingetippter Schlüssel
        // soll sich prüfen lassen, bevor er gespeichert wird. Die Werte werden
        // deshalb als vorläufig übergeben und nichts geschrieben — eine
        // Prüfung darf nichts hinterlassen.
        $anbieter = (new MetadataFactory($this->config, new HttpClient()))->nach($quelle, [
            'tmdb_api_key' => $this->param('tmdb_api_key'),
            'omdb_api_key' => $this->param('omdb_api_key'),
        ]);

        try {
            return $this->json(['ok' => true, 'message' => $anbieter->test()]);
        } catch (\Throwable $fehler) {
            return $this->json(['ok' => false, 'message' => $fehler->getMessage()]);
        }
    }

    // --- Hilfen -------------------------------------------------------------

    /**
     * Schreibt und faengt dabei doppelte Namen ab. Alle drei Bereiche haben
     * einen eindeutigen Namen; ohne diese Huelle bekaeme der Benutzer bei einer
     * Namensdopplung eine Fehlerseite statt eines Hinweises.
     *
     * @param array<string, mixed> $daten
     */
    private function schreibe(string $tabelle, int $id, array $daten, string $pfad): string
    {
        try {
            $id > 0
                ? $this->database->update($tabelle, $daten, 'id = ?', [$id])
                : $this->database->insert($tabelle, $daten);
        } catch (\PDOException $fehler) {
            if (str_contains($fehler->getMessage(), '1062')) {
                // Bei Konten heisst das Feld «username»; mit «name» allein
                // lautete die Meldung dort «Den Namen  gibt es hier schon.»
                return $this->fehler($pfad, sprintf(
                    'Den Namen %s gibt es hier schon.',
                    (string) ($daten['name'] ?? $daten['username'] ?? '')
                ));
            }

            throw $fehler;
        }

        return $this->redirect($pfad . '?gespeichert=1');
    }

    /** Holt ein gespeichertes Geheimnis, wenn das Formular es leer gelassen hat. */
    private function altesGeheimnis(string $tabelle, int $id, string $feld): string
    {
        if ($id <= 0) {
            return '';
        }

        $alt = json_decode(
            (string) $this->database->scalar("SELECT settings FROM `$tabelle` WHERE id = ?", [$id]),
            true
        ) ?: [];

        return (string) ($alt[$feld] ?? '');
    }

    private function istLetzterAdmin(int $id): bool
    {
        $istAdmin = $this->database->scalar(
            'SELECT id FROM app_user WHERE id = ? AND role = ?',
            [$id, 'admin']
        );

        if ($istAdmin === null) {
            return false;
        }

        return (int) $this->database->scalar('SELECT COUNT(*) FROM app_user WHERE role = ?', ['admin']) <= 1;
    }

    private function fehler(string $pfad, string $meldung): string
    {
        return $this->redirect($pfad . '?fehler=' . urlencode($meldung));
    }
}
