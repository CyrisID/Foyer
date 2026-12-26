<?php

declare(strict_types=1);

namespace App\Setup;

use App\Core\TlsProbe;
use App\Media\Ffprobe;

/**
 * Prueft vor der Installation, ob die Umgebung passt.
 *
 * Der Grundgedanke: alles, was spaeter im Betrieb schiefgehen kann und sich
 * hier schon erkennen laesst, soll hier auffallen. Ein fehlendes Schreibrecht
 * ist zehn Minuten nach der Installation ein Raetsel, an dieser Stelle ein
 * Satz.
 *
 * Manches laesst sich aus einer FastCGI-Anfrage heraus nicht sicher
 * beantworten. Diese Pruefungen sind nicht zwingend und sagen offen, dass sie
 * nur eine Vermutung sind, statt eine Gewissheit vorzutaeuschen.
 */
final class Requirements
{
    private const EXTENSIONS = [
        'pdo_mysql' => 'Datenbankzugriff',
        'json'      => 'Konfiguration und Schnittstelle',
        'curl'      => 'Indexer und Download-Clients',
        'mbstring'  => 'Titelnormalisierung',
        'simplexml' => 'Newznab-Antworten',
        'fileinfo'  => 'Dateierkennung beim Import',
        'openssl'   => 'HTTPS zu Indexern',
    ];

    public function __construct(
        private readonly string $rootPath,
        /** Der in der Konfiguration eingetragene Pfad zu ffprobe, falls es einen gibt. */
        private readonly string $ffprobeEintrag = '',
    ) {
    }

    /** @return list<Requirement> */
    public function check(): array
    {
        return [
            ...$this->php(),
            ...$this->erweiterungen(),
            ...$this->schreibrechte(),
            ...$this->umgebung(),
            ...$this->kuer(),
        ];
    }

    /**
     * Nur die Pflichtpunkte, für die Schritte nach der Prüfung.
     *
     * Die übrigen kosten Zeit: die Netzprobe wartet ohne Internet bis zu
     * zwanzig Sekunden, und ffprobe wird eigens gestartet. Bis 0.8.49 lief
     * beides bei jedem Schritt mit.
     *
     * @return list<Requirement>
     */
    public function pflicht(): array
    {
        return array_values(array_filter(
            [...$this->php(), ...$this->erweiterungen(), ...$this->schreibrechte(), $this->webConfig()],
            static fn (Requirement $punkt): bool => $punkt->mandatory
        ));
    }

    /** @return list<Requirement> */
    private function php(): array
    {
        $ergebnisse = [];

        $ergebnisse[] = new Requirement(
            'PHP 8.3 oder neuer',
            PHP_VERSION_ID >= 80300,
            PHP_VERSION,
            hint: 'Ältere Versionen kennen die verwendete Syntax nicht.'
        );

        $vendor = is_file($this->rootPath . '/vendor/autoload.php');

        $ergebnisse[] = new Requirement(
            'Composer-Abhängigkeiten',
            $vendor,
            $vendor ? 'installiert' : 'fehlen',
            hint: $vendor ? '' : 'composer install --no-dev ausführen.'
        );

        // Ein zu knappes Speicherlimit faellt erst beim Einlesen eines grossen
        // Ordners auf, und dann mit einer weissen Seite.
        $limit = $this->speicherlimit();
        $genug = $limit === 0 || $limit >= 256 * 1024 * 1024;

        $ergebnisse[] = new Requirement(
            'Speichergrenze',
            $genug,
            $limit === 0 ? 'unbegrenzt' : $this->lesbar($limit),
            mandatory: false,
            hint: $genug ? '' : 'Mindestens 256M empfohlen. Bei grossen Ordnern reicht weniger nicht.'
        );

        // open_basedir wuerde jeden Medienordner ausserhalb des Programmpfads
        // unerreichbar machen.
        $basedir = trim((string) ini_get('open_basedir'));

        $ergebnisse[] = new Requirement(
            'open_basedir',
            $basedir === '',
            $basedir === '' ? 'nicht gesetzt' : $basedir,
            mandatory: false,
            hint: $basedir === '' ? ''
                : 'Ist es gesetzt, sind Medienordner ausserhalb dieser Pfade unerreichbar.'
        );

        return $ergebnisse;
    }

    /** @return list<Requirement> */
    private function erweiterungen(): array
    {
        $ergebnisse = [];

        foreach (self::EXTENSIONS as $name => $zweck) {
            $geladen = extension_loaded($name);

            $ergebnisse[] = new Requirement(
                "Erweiterung $name",
                $geladen,
                $geladen ? 'geladen' : 'fehlt',
                hint: $geladen ? '' : "Wird gebraucht für: $zweck. In der php.ini aktivieren."
            );
        }

        // zip braucht nur das Update im Browser, nicht die laufende Anwendung.
        // Deshalb ein Hinweis und keine Pflicht.
        $zip = extension_loaded('zip');

        $ergebnisse[] = new Requirement(
            'Erweiterung zip',
            $zip,
            $zip ? 'geladen' : 'fehlt',
            mandatory: false,
            hint: $zip ? ''
                : 'Für Updates im Browser nötig: ohne sie lässt sich kein Paket öffnen. '
                . 'In der php.ini aktivieren.'
        );

        return $ergebnisse;
    }

    /** @return list<Requirement> */
    private function schreibrechte(): array
    {
        $ergebnisse = [];

        $ordner = [
            'config'     => 'Konfigurationsdatei',
            // var selbst, nicht nur seine Unterordner: dorthin kommt die
            // Sperrdatei, mit der sich der Installer nach getaner Arbeit
            // schliesst.
            'var'        => 'Sperrdatei nach der Einrichtung',
            'var/cache'  => 'Vorlagen-Cache',
            'var/log'    => 'Protokolle',
            'var/backup' => 'Sicherungen vor jedem Update',
        ];

        foreach ($ordner as $pfad => $zweck) {
            $voll = $this->rootPath . '/' . $pfad;

            // Fehlende Ordner anlegen statt bemaengeln: liegt das Recht auf
            // dem uebergeordneten Ordner, ist die Sache damit erledigt.
            if (!is_dir($voll)) {
                @mkdir($voll, 0o775, true);
            }

            $probe = self::schreibprobe($voll);

            $ergebnisse[] = new Requirement(
                "Schreibrecht auf $pfad",
                $probe === null,
                $probe === null ? 'vorhanden' : 'fehlt',
                hint: $probe === null ? ''
                    : "Der IIS-Anwendungspool braucht Schreibrecht für: $zweck. $probe"
            );
        }

        return $ergebnisse;
    }

    /**
     * Prueft ein Schreibrecht, indem tatsaechlich geschrieben wird.
     *
     * is_writable() genuegt unter Windows nicht: es sieht das
     * Schreibschutz-Attribut an, wertet die NTFS-Berechtigungen aber nicht
     * zuverlaessig aus. Es meldet dann "vorhanden", waehrend der erste echte
     * Schreibversuch an "Permission denied" scheitert.
     *
     * @return string|null Meldung, wenn es nicht geht; null, wenn es geht.
     */
    public static function schreibprobe(string $ordner): ?string
    {
        if (!is_dir($ordner)) {
            return 'Der Ordner ist nicht vorhanden und liess sich nicht anlegen.';
        }

        $datei = $ordner . DIRECTORY_SEPARATOR . '.foyer-schreibprobe';

        $vorher = error_get_last();
        $erfolg = @file_put_contents($datei, 'probe');

        if ($erfolg === false) {
            $fehler = error_get_last();

            // Die Fehlermeldung von PHP mitgeben: sie nennt den Grund, und
            // "Permission denied" ist etwas anderes als "No such file".
            return $fehler !== null && $fehler !== $vorher
                ? trim((string) preg_replace('/^file_put_contents\([^)]*\): /', '', $fehler['message']))
                : 'Das Schreiben wurde abgewiesen.';
        }

        @unlink($datei);

        return null;
    }

    /**
     * Die web.config muss neben index.php liegen. IIS liest sie nur im
     * Wurzelverzeichnis der Site und darunter; im uebergeordneten
     * Programmordner wird sie nie gelesen, und dann greift die
     * Umschreibung nicht.
     */
    private function webConfig(): Requirement
    {
        $amPlatz = is_file($this->rootPath . '/public/web.config');

        return new Requirement(
            'web.config neben index.php',
            $amPlatz,
            $amPlatz ? 'vorhanden' : 'fehlt',
            hint: $amPlatz ? ''
                : 'Ohne sie greift die Umschreibung nicht und jede Adresse ausser der Startseite '
                . 'endet in einem 404 von IIS. Sie gehört in den Ordner public.'
        );
    }

    /** @return list<Requirement> */
    private function umgebung(): array
    {
        $ergebnisse = [$this->webConfig()];

        // Ohne URL Rewrite landet jede Adresse ausser der Startseite im Nichts.
        $rewrite = isset($_SERVER['IIS_UrlRewriteModule']) || isset($_SERVER['HTTP_X_ORIGINAL_URL']);

        $ergebnisse[] = new Requirement(
            'IIS URL Rewrite',
            $rewrite,
            $rewrite ? 'aktiv' : 'nicht erkannt',
            mandatory: false,
            hint: $rewrite ? ''
                : 'Von hier aus nicht sicher erkennbar. Die Probe unter dieser Liste sagt es genau.'
        );

        // Der Hintergrunddienst braucht php.exe. Die Weboberflaeche laeuft
        // unter FastCGI mit php-cgi.exe, das ist eine andere Datei.
        $cli = $this->phpCliPfad();

        $ergebnisse[] = new Requirement(
            'PHP für die Befehlszeile',
            $cli !== null,
            $cli ?? 'nicht gefunden',
            mandatory: false,
            hint: $cli !== null ? ''
                : 'Der Hintergrunddienst braucht php.exe. Die Weboberfläche läuft unter FastCGI '
                . 'mit php-cgi.exe; beide liegen normalerweise im selben Ordner.'
        );

        // Ohne gesetzte Zeitzone rechnet PHP in UTC und die Anzeige weicht von
        // der Uhr an der Wand ab.
        $zone    = date_default_timezone_get();
        $gesetzt = trim((string) ini_get('date.timezone')) !== '' || $zone !== 'UTC';

        $ergebnisse[] = new Requirement(
            'Zeitzone',
            $gesetzt,
            $zone . ', jetzt ' . date('H:i'),
            mandatory: false,
            hint: $gesetzt ? '' : 'Im nächsten Schritt setzen oder in der php.ini eintragen.'
        );

        // Ohne Wurzelzertifikate scheitert jede Verbindung nach draussen:
        // Indexer, Metadaten, Plex. Der Fehler sieht an jeder Stelle anders
        // aus, deshalb wird er hier einmal festgestellt und benannt.
        $tls = (new TlsProbe())->pruefe();

        $ergebnisse[] = new Requirement(
            'Gesicherte Verbindungen',
            $tls['ok'],
            $tls['ok'] ? 'möglich' : ($tls['grund'] === 'zertifikat' ? 'Zertifikat abgelehnt' : 'kein Zugang'),
            mandatory: false,
            hint: $tls['ok'] ? '' : $tls['rat']
        );

        // Welches Bündel dabei zum Zuge kommt, gehört sichtbar dazu: das
        // beigelegte altert, das des Systems nicht.
        $ergebnisse[] = new Requirement(
            'Wurzelzertifikate',
            !\App\Core\Zertifikate::veraltet(),
            \App\Core\Zertifikate::herkunft(),
            mandatory: false,
            hint: \App\Core\Zertifikate::veraltet()
                ? 'Das beigelegte Bündel ist über ein Jahr alt. Lade es neu von '
                . 'https://curl.se/docs/caextract.html und überschreibe tools\\cacert.pem.'
                : (\App\Core\Zertifikate::istBeigelegtes()
                    ? 'Das beigelegte Bündel wird benutzt, weil auf dem Server keines eingerichtet ist. '
                    . 'Das genügt; ein in der php.ini eingetragenes bliebe allerdings von selbst aktuell.'
                    : '')
        );

        $frei = (int) @disk_free_space($this->rootPath);

        $ergebnisse[] = new Requirement(
            'Platz auf dem Programmlaufwerk',
            $frei === 0 || $frei > 1024 ** 3,
            $frei === 0 ? 'unbekannt' : $this->lesbar($frei),
            mandatory: false,
            hint: $frei > 0 && $frei <= 1024 ** 3
                ? 'Weniger als ein Gigabyte. Sicherungen und Protokolle brauchen Platz.' : ''
        );

        return $ergebnisse;
    }

    /** @return list<Requirement> */
    private function kuer(): array
    {
        $ffprobe = new Ffprobe($this->rootPath, $this->ffprobeEintrag);
        $befund  = $ffprobe->pruefe();

        // Nur die ersten Orte nennen: der Suchpfad hat auf einem Windows-Server
        // gern dreissig Eintraege, und die Liste soll hilfreich sein, nicht
        // erschlagend.
        $orte = array_slice($ffprobe->kandidaten(), 0, 3);

        return [new Requirement(
            'ffprobe',
            $befund['ok'],
            $befund['ok'] ? (string) $befund['version'] : 'nicht gefunden',
            mandatory: false,
            hint: $befund['ok']
                ? (string) $befund['pfad']
                : 'Ohne ffprobe fehlen Codec- und Auflösungsangaben zu importierten Dateien; alles '
                . 'Übrige funktioniert. Am einfachsten legst du ffprobe.exe nach tools\\ neben das '
                . 'Programm. Gesucht wird unter anderem in: ' . implode(', ', $orte)
        )];
    }

    /**
     * Sucht die Befehlszeilenfassung von PHP.
     *
     * Unter FastCGI zeigt PHP_BINARY auf php-cgi.exe. Der Dienst braucht php.exe,
     * und die liegt fast immer daneben. Findet sich dort nichts, wird der
     * Suchpfad abgeklappert.
     */
    public function phpCliPfad(): ?string
    {
        $windows = DIRECTORY_SEPARATOR === '\\';
        $name    = $windows ? 'php.exe' : 'php';

        $kandidaten = [];

        if (basename(PHP_BINARY) === $name) {
            $kandidaten[] = PHP_BINARY;
        }

        $kandidaten[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $name;

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $teil) {
            if (trim($teil) !== '') {
                $kandidaten[] = rtrim($teil, '/\\') . DIRECTORY_SEPARATOR . $name;
            }
        }

        foreach ($kandidaten as $kandidat) {
            if (is_file($kandidat)) {
                return $kandidat;
            }
        }

        return null;
    }

    /** @param list<Requirement> $ergebnisse */
    public function allMandatoryMet(array $ergebnisse): bool
    {
        foreach ($ergebnisse as $ergebnis) {
            if ($ergebnis->mandatory && !$ergebnis->met) {
                return false;
            }
        }

        return true;
    }

    private function speicherlimit(): int
    {
        $wert = trim((string) ini_get('memory_limit'));

        if ($wert === '' || $wert === '-1') {
            return 0;
        }

        return match (strtolower(substr($wert, -1))) {
            'g'     => (int) $wert * 1024 ** 3,
            'm'     => (int) $wert * 1024 ** 2,
            'k'     => (int) $wert * 1024,
            default => (int) $wert,
        };
    }

    private function lesbar(int $bytes): string
    {
        $einheiten = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index     = min((int) floor(log(max($bytes, 1), 1024)), count($einheiten) - 1);

        return number_format($bytes / 1024 ** $index, $index > 2 ? 1 : 0, ',', '.') . ' ' . $einheiten[$index];
    }
}
