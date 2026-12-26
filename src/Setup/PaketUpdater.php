<?php

declare(strict_types=1);

namespace App\Setup;

use App\Core\Database;
use App\Core\Version;

/**
 * Update aus einer hochgeladenen ZIP-Datei.
 *
 * Der Ablauf ist zweigeteilt, und das mit Absicht: erst werden die Dateien
 * getauscht, dann laeuft in einer *neuen* Anfrage die Schemamigration. Wuerde
 * beides in einem Durchgang passieren, liefe die Migration mit den Klassen der
 * alten Fassung, die PHP beim Start geladen hat — und die kennt die neue
 * Migration womoeglich gar nicht.
 *
 * Was nie angefasst wird, steht in SCHONEN. Alles andere kommt aus dem Paket.
 */
final class PaketUpdater
{
    /**
     * Dateien und Ordner, die das Paket nicht ueberschreiben darf.
     *
     * `config/config.php` traegt die Zugangsdaten zur Datenbank — ein
     * Ueberschreiben wuerde die Installation lahmlegen. Unter `var` liegen
     * Sperrdatei, Protokoll, Cache und die Sicherungen; letztere ausgerechnet
     * beim Update zu verlieren waere absurd. `tools/ffprobe.exe` gehoert dem
     * Betreiber und liegt aus Groessengruenden nicht im Paket: waere sie hier
     * nicht ausgenommen, verschwaende sie beim Aufraeumen.
     */
    private const SCHONEN = [
        'config/config.php',
        'var/',
        'tools/ffprobe.exe',
        'tools/ffmpeg.exe',
    ];

    /**
     * Wo geloescht werden darf, was das neue Paket nicht mehr enthaelt.
     *
     * Nur reine Programmordner. Ohne dieses Aufraeumen bliebe eine entfernte
     * Klasse oder Vorlage liegen und wuerde weiter geladen — so ueberlebt eine
     * geloeschte Datei drei Updates und niemand versteht, warum sich das
     * Verhalten nicht aendert. `db/migrations` steht bewusst nicht dabei:
     * dort etwas zu loeschen wuerde die Kette zerreissen. `public/assets`
     * schon: dort schreibt zur Laufzeit niemand, und ein abgeloestes Bild
     * soll nicht als Leiche ausgeliefert werden.
     */
    private const AUFRAEUMEN = ['src', 'templates', 'bin', 'public/assets'];

    /**
     * Liegt unter var/, solange das Update sichert und Dateien tauscht.
     *
     * Der Worker nimmt dann nichts an. Ein Auftrag mitten im Tausch faende
     * halb alte, halb neue Klassen vor; danach meldet die Versionsdatei die
     * neue Fassung, und der Worker startet neu, bevor er weiterarbeitet.
     */
    public const SPERRE = 'paketupdate.lock';

    /** Liess sich der kompilierte Zwischenspeicher verwerfen? */
    private bool $opcacheVerworfen = true;

    public function __construct(
        private readonly Database $database,
        private readonly string $wurzel,
    ) {
    }

    /**
     * Unter welchem Konto laeuft PHP hier?
     *
     * IIS setzt im Arbeitsprozess die Umgebungsvariable APP_POOL_ID; ueber
     * FastCGI erbt PHP sie. Damit laesst sich der Rechtebefehl mit dem
     * *richtigen* Namen ausgeben, statt einen zu erfinden — eine geratene
     * Angabe endet mit «Zuordnungen von Kontennamen und Sicherheitskennungen
     * wurden nicht durchgefuehrt», und dann sucht man den Fehler bei sich.
     *
     * Der Pfad ueber APP_POOL_ID gilt nur bei der Standardkennung
     * ApplicationPoolIdentity. Laeuft der Pool unter einem eigenen Konto, ist
     * «IIS AppPool\...» die falsche Kennung — deshalb wird zusaetzlich das
     * angemeldete Konto genannt, wenn es sich ermitteln laesst.
     */
    public function dienstkonto(): ?string
    {
        $pool = getenv('APP_POOL_ID') ?: ($_SERVER['APP_POOL_ID'] ?? '');

        if (is_string($pool) && trim($pool) !== '') {
            return 'IIS AppPool\\' . trim($pool);
        }

        $benutzer = getenv('USERNAME') ?: ($_SERVER['USERNAME'] ?? '');
        $domaene  = getenv('USERDOMAIN') ?: ($_SERVER['USERDOMAIN'] ?? '');

        if (is_string($benutzer) && trim($benutzer) !== '') {
            return (is_string($domaene) && trim($domaene) !== '' ? trim($domaene) . '\\' : '')
                . trim($benutzer);
        }

        return null;
    }

    /** Der Befehl, der die fehlenden Rechte setzt — oder der Weg zum Kontonamen. */
    private function rechtebefehl(): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return 'Der Dienst, unter dem PHP läuft, braucht Schreibrecht auf ' . $this->wurzel . '.';
        }

        $konto = $this->dienstkonto();

        if ($konto === null) {
            return 'Der Anwendungspool braucht Änderungsrecht auf ' . $this->wurzel
                . '. Welcher Pool das ist, zeigt: %windir%\\system32\\inetsrv\\appcmd list app'
                . ' — dann: icacls "' . $this->wurzel . '" /grant "IIS AppPool\\NAME":(OI)(CI)M';
        }

        return 'Läuft als ' . $konto . '. Dieses Konto braucht Änderungsrecht: '
            . 'icacls "' . $this->wurzel . '" /grant "' . $konto . '":(OI)(CI)M'
            . ' — schlägt das mit «Zuordnungen von Kontennamen» fehl, läuft der Pool unter '
            . 'einem eigenen Konto; dann dieses eintragen.';
    }

    /**
     * Was fehlt, damit ein Update aus einer ZIP-Datei moeglich ist?
     *
     * Geprueft wird durch Tun, nicht durch Nachfragen: `is_writable()` sieht
     * unter Windows nur das Schreibschutz-Attribut und nicht die NTFS-Rechte,
     * meldet also «geht» und der erste echte Schreibversuch scheitert.
     *
     * @return list<array{name:string, erfuellt:bool, rat:string}>
     */
    public function voraussetzungen(): array
    {
        $befunde = [];

        $befunde[] = [
            'name'     => 'PHP-Erweiterung zip',
            'erfuellt' => class_exists(\ZipArchive::class),
            'rat'      => 'In der php.ini die Zeile extension=zip einschalten und den '
                . 'Anwendungspool durchstarten. Ohne sie lässt sich kein Paket öffnen.',
        ];

        $befunde[] = [
            'name'     => 'Schreibrecht auf dem Programmordner',
            'erfuellt' => $this->schreibprobe($this->wurzel),
            'rat'      => $this->rechtebefehl(),
        ];

        foreach (['src', 'templates', 'public', 'bin', 'db'] as $ordner) {
            if (!$this->schreibprobe($this->wurzel . '/' . $ordner)) {
                $befunde[] = [
                    'name'     => "Schreibrecht auf $ordner",
                    'erfuellt' => false,
                    'rat'      => "Ohne Schreibrecht auf $ordner lassen sich die Programmdateien "
                        . 'nicht tauschen. ' . $this->rechtebefehl(),
                ];
            }
        }

        $befunde[] = [
            'name'     => 'Platz für die Sicherung',
            'erfuellt' => ($frei = @disk_free_space($this->wurzel)) === false || $frei > 200 * 1024 * 1024,
            'rat'      => 'Unter 200 MB freier Platz. Die Sicherung vor dem Update braucht Raum.',
        ];

        return $befunde;
    }

    /**
     * Wieviel nimmt PHP ueberhaupt entgegen?
     *
     * Zwei Schrauben, und es gilt die kleinere: `upload_max_filesize` fuer die
     * Datei, `post_max_size` fuer die ganze Anfrage. Wird die zweite gerissen,
     * leert PHP $_POST und $_FILES **ohne Fehlercode** — die Anwendung sieht
     * dann eine Anfrage ganz ohne Datei und meldet «nichts ausgewaehlt»,
     * obwohl sehr wohl etwas ausgewaehlt war. Deshalb steht die Grenze in der
     * Maske, bevor jemand sie reisst.
     */
    public function hoechstgroesse(): int
    {
        $lies = static function (string $name): int {
            $roh = trim((string) ini_get($name));

            if ($roh === '') {
                return PHP_INT_MAX;
            }

            $zahl   = (int) $roh;
            $einheit = strtolower(substr($roh, -1));

            return match ($einheit) {
                'g'     => $zahl * 1024 * 1024 * 1024,
                'm'     => $zahl * 1024 * 1024,
                'k'     => $zahl * 1024,
                default => $zahl,
            };
        };

        return min($lies('upload_max_filesize'), $lies('post_max_size'));
    }

    public function bereit(): bool
    {
        foreach ($this->voraussetzungen() as $befund) {
            if (!$befund['erfuellt']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sieht in das Paket, ohne etwas zu veraendern.
     *
     * Ein falsches ZIP soll hier auffallen und nicht erst, nachdem die halbe
     * Installation ueberschrieben ist.
     *
     * @return array{version:string, schema:int, wurzel:string, dateien:int, migrationen:list<string>}
     */
    public function pruefePaket(string $zipPfad): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Die PHP-Erweiterung zip fehlt. Ohne sie lässt sich kein Paket öffnen.');
        }

        $zip    = new \ZipArchive();
        $status = $zip->open($zipPfad);

        if ($status !== true) {
            throw new \RuntimeException("Die Datei liess sich nicht als ZIP öffnen (Code $status).");
        }

        try {
            $wurzel = $this->paketwurzel($zip);

            foreach (['src/Core/Version.php', 'public/index.php', 'composer.json'] as $datei) {
                if ($zip->locateName($wurzel . $datei) === false) {
                    throw new \RuntimeException(
                        "Im Paket fehlt $datei. Das sieht nicht nach einem Foyer-Paket aus."
                    );
                }
            }

            $versionsdatei = (string) $zip->getFromName($wurzel . 'src/Core/Version.php');

            if (preg_match("/APP\s*=\s*'([^']+)'/", $versionsdatei, $m) !== 1) {
                throw new \RuntimeException('Im Paket steht keine lesbare Versionsnummer.');
            }

            preg_match('/SCHEMA\s*=\s*(\d+)/', $versionsdatei, $s);

            $migrationen = [];
            $dateien     = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);

                if (!str_starts_with($name, $wurzel) || str_ends_with($name, '/')) {
                    continue;
                }

                $dateien++;
                $relativ = substr($name, strlen($wurzel));

                if (str_starts_with($relativ, 'db/migrations/') && str_ends_with($relativ, '.sql')) {
                    $migrationen[] = basename($relativ);
                }
            }

            sort($migrationen);

            return [
                'version'     => $m[1],
                'schema'      => (int) ($s[1] ?? 0),
                'wurzel'      => $wurzel,
                'dateien'     => $dateien,
                'migrationen' => $migrationen,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Spielt das Paket ein: sichern, pruefen, tauschen.
     *
     * Die Schemamigration passiert absichtlich *nicht* hier — siehe Klassenkopf.
     *
     * @param callable(string):void|null $melde
     * @return array{von:string, nach:string, ersetzt:int, neu:int, geloescht:int,
     *     geschont:list<string>, sicherung_db:?string, sicherung_dateien:string,
     *     opcache:bool}
     */
    public function einspielen(string $zipPfad, ?callable $melde = null): array
    {
        $sag  = $melde ?? static function (string $meldung): void {};
        $info = $this->pruefePaket($zipPfad);
        $von  = Version::APP;

        if (!$this->bereit()) {
            throw new \RuntimeException(
                'Die Voraussetzungen für ein Update aus dem Paket sind nicht erfüllt. '
                . 'Die Systemseite nennt, welche.'
            );
        }

        $zip = new \ZipArchive();

        if ($zip->open($zipPfad) !== true) {
            throw new \RuntimeException('Das Paket liess sich nicht öffnen.');
        }

        try {
            // 1) Erst einsammeln, was getauscht werden soll, und pruefen, ob es
            //    sich schreiben laesst. Unter Windows haelt ein anderer Prozess
            //    durchaus eine Datei fest; das soll auffallen, *bevor* die
            //    Haelfte getauscht ist.
            $sag('Paket wird gelesen.');

            // Kommt dieselbe Version noch einmal, ist meist beim Bauen des
            // Pakets etwas schiefgegangen. Ohne Hinweis faellt das niemandem
            // auf: die Dateien werden ersetzt, der Bericht sieht normal aus,
            // und nur die Zahl im Fuss bleibt stehen. Damit bliebe auch die
            // Versionsangabe an app.css konstant, und Browser behielten das
            // alte Stylesheet.
            //
            // Kein Abbruch: es gibt gute Gruende, dieselbe Version noch einmal
            // einzuspielen. Aber es soll dastehen.
            if ($info['version'] === \App\Core\Version::APP) {
                $sag(sprintf(
                    'Achtung: Das Paket hat dieselbe Version wie der laufende Stand (%s). '
                    . 'Wenn du eine neuere erwartet hast, stimmt am Paket etwas nicht.',
                    $info['version']
                ));
            }

            $vorhaben = $this->vorhaben($zip, $info['wurzel']);
            $gesperrt = $this->gesperrteZiele(array_keys($vorhaben));

            if ($gesperrt !== []) {
                throw new \RuntimeException(
                    'Diese Dateien lassen sich nicht ersetzen, vermutlich hält sie ein anderer '
                    . 'Prozess fest: ' . implode(', ', array_slice($gesperrt, 0, 5))
                    . (count($gesperrt) > 5 ? ' und weitere' : '')
                    . '. Halte den Worker-Dienst an und versuche es erneut.'
                );
            }

            // Ab hier haelt der Worker still, bis die Dateien getauscht
            // sind. Das schuetzt auch die Datenbanksicherung davor, dass
            // waehrenddessen eine Aufgabe schreibt.
            $sperre = $this->wurzel . '/var/' . self::SPERRE;
            @file_put_contents($sperre, date('c') . ' ' . $von . ' -> ' . $info['version']);

            try {
                // 2) Zwei Sicherungen: die Datenbank und der Programmstand.
                //    Die zweite ist der Rueckweg, wenn das neue Paket nicht
                //    taugt.
                $sag('Datenbank wird gesichert.');
                $sicherungDb = (new Updater($this->database, $this->wurzel))->backup();
                $sag('Sicherung: ' . basename($sicherungDb));

                $sag('Bisheriger Programmstand wird gesichert.');
                $sicherungDateien = $this->programmSichern($von);
                $sag('Sicherung: ' . basename($sicherungDateien));

                // 3) Tauschen.
                $sag('Dateien werden ersetzt.');
                [$ersetzt, $neu] = $this->schreiben($zip, $vorhaben);

                $sag('Entfallene Dateien werden aufgeräumt.');
                $geloescht = $this->aufraeumen(array_keys($vorhaben));

                $sag('Vorlagen-Cache wird geleert.');
                Updater::cacheLeeren($this->wurzel);
            } finally {
                @unlink($sperre);
            }

            // Netz fuer den Fall, dass opcache_invalidate gesperrt ist
            // (opcache.restrict_api). Scheitert auch das, meldet es der
            // Bericht — sonst suchte niemand dort nach der Ursache.
            $this->opcacheVerworfen = function_exists('opcache_reset')
                ? (bool) @opcache_reset()
                : true;

            $sag(sprintf('%d Dateien ersetzt, %d neu, %d entfernt.', $ersetzt, $neu, $geloescht));

            return [
                'von'       => $von,
                'nach'      => $info['version'],
                'ersetzt'   => $ersetzt,
                'neu'       => $neu,
                'geloescht' => $geloescht,
                'geschont'  => self::SCHONEN,
                'sicherung_db'      => $sicherungDb,
                'sicherung_dateien' => $sicherungDateien,
                'opcache'           => $this->opcacheVerworfen,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Welche Datei aus dem Paket landet wo?
     *
     * @return array<string, string> Zielpfad relativ => Name im Archiv
     */
    private function vorhaben(\ZipArchive $zip, string $wurzel): array
    {
        $vorhaben = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (!str_starts_with($name, $wurzel) || str_ends_with($name, '/')) {
                continue;
            }

            $relativ = substr($name, strlen($wurzel));

            if ($relativ === '' || $this->geschont($relativ)) {
                continue;
            }

            $vorhaben[$relativ] = $name;
        }

        return $vorhaben;
    }

    /**
     * @param list<string> $ziele
     * @return list<string>
     */
    private function gesperrteZiele(array $ziele): array
    {
        $gesperrt = [];

        foreach ($ziele as $relativ) {
            $pfad = $this->wurzel . '/' . $relativ;

            if (!is_file($pfad)) {
                continue;
            }

            $griff = @fopen($pfad, 'ab');

            if ($griff === false) {
                $gesperrt[] = $relativ;
                continue;
            }

            fclose($griff);
        }

        return $gesperrt;
    }

    /**
     * @param array<string, string> $vorhaben
     * @return array{0:int, 1:int} ersetzt, neu
     */
    private function schreiben(\ZipArchive $zip, array $vorhaben): array
    {
        $ersetzt = 0;
        $neu     = 0;

        foreach ($vorhaben as $relativ => $imArchiv) {
            $ziel   = $this->wurzel . '/' . $relativ;
            $ordner = dirname($ziel);

            if (!is_dir($ordner) && !mkdir($ordner, 0o775, true) && !is_dir($ordner)) {
                throw new \RuntimeException("Ordner $ordner liess sich nicht anlegen.");
            }

            $inhalt = $zip->getFromName($imArchiv);

            if ($inhalt === false) {
                throw new \RuntimeException("Datei $relativ liess sich nicht aus dem Paket lesen.");
            }

            $bestand = is_file($ziel);

            // Rueckgabewert auswerten: file_put_contents scheitert still, und
            // eine halb geschriebene Programmdatei ist schlimmer als ein
            // abgebrochenes Update.
            if (file_put_contents($ziel, $inhalt) === false) {
                throw new \RuntimeException("Datei $relativ liess sich nicht schreiben.");
            }

            // Ohne dieses Verwerfen liefert PHP im naechsten Schritt weiter den
            // kompilierten Stand von *vorher*. Der Schemanachzug schriebe dann
            // die alte Programmversion in die Datenbank, und die Systemseite
            // meldete auf ewig ein Update, das gerade eingespielt wurde.
            // opcache.revalidate_freq steht ueblicherweise auf zwei Sekunden —
            // genau die Spanne, in der die zweite Anfrage eintrifft.
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($ziel, true);
            }

            $bestand ? $ersetzt++ : $neu++;
        }

        // Der realpath-Cache haelt Groesse und Zeitstempel ebenfalls fest.
        clearstatcache(true);

        return [$ersetzt, $neu];
    }

    /**
     * Loescht unter AUFRAEUMEN, was im neuen Paket nicht mehr vorkommt.
     *
     * @param list<string> $behalten Zielpfade aus dem Paket
     */
    private function aufraeumen(array $behalten): int
    {
        $bekannt   = array_flip($behalten);
        $geloescht = 0;

        foreach (self::AUFRAEUMEN as $ordner) {
            $wurzel = $this->wurzel . '/' . $ordner;

            if (!is_dir($wurzel)) {
                continue;
            }

            $lauf = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($wurzel, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($lauf as $eintrag) {
                if ($eintrag->isDir()) {
                    @rmdir($eintrag->getPathname());
                    continue;
                }

                $relativ = str_replace('\\', '/', substr($eintrag->getPathname(), strlen($this->wurzel) + 1));

                if (isset($bekannt[$relativ]) || $this->geschont($relativ)) {
                    continue;
                }

                $pfad = $eintrag->getPathname();

                if (@unlink($pfad)) {
                    if (function_exists('opcache_invalidate')) {
                        @opcache_invalidate($pfad, true);
                    }

                    $geloescht++;
                }
            }
        }

        return $geloescht;
    }

    /** Der Programmstand vor dem Update, als ZIP. Ohne vendor und var. */
    private function programmSichern(string $version): string
    {
        $ordner = $this->wurzel . '/var/backup';

        if (!is_dir($ordner) && !mkdir($ordner, 0o775, true) && !is_dir($ordner)) {
            throw new \RuntimeException("Sicherungsordner $ordner liess sich nicht anlegen.");
        }

        $datei = $ordner . '/' . date('Y-m-d_His') . '_programm-' . $version . '.zip';
        $zip   = new \ZipArchive();

        if ($zip->open($datei, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Sicherungsdatei $datei liess sich nicht anlegen.");
        }

        // vendor bleibt draussen: es kommt unveraendert aus dem Paket und
        // wuerde die Sicherung verzehnfachen. var ebenso, dort liegt die
        // Sicherung selbst.
        $ueberspringen = ['vendor', 'var'];

        $lauf = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->wurzel, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($lauf as $eintrag) {
            if ($eintrag->isDir()) {
                continue;
            }

            $relativ = str_replace('\\', '/', substr($eintrag->getPathname(), strlen($this->wurzel) + 1));

            if (in_array(explode('/', $relativ)[0], $ueberspringen, true)) {
                continue;
            }

            $zip->addFile($eintrag->getPathname(), $relativ);
        }

        $zip->close();

        return $datei;
    }

    /** Liegt alles im Archiv unter einem gemeinsamen Ordner? Dann ist der die Wurzel. */
    private function paketwurzel(\ZipArchive $zip): string
    {
        if ($zip->locateName('src/Core/Version.php') !== false) {
            return '';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);

            if (str_ends_with($name, '/src/Core/Version.php')) {
                return substr($name, 0, -strlen('src/Core/Version.php'));
            }
        }

        throw new \RuntimeException(
            'Im Paket ist kein src/Core/Version.php zu finden. Das sieht nicht nach einem Foyer-Paket aus.'
        );
    }

    private function geschont(string $relativ): bool
    {
        foreach (self::SCHONEN as $muster) {
            if (str_ends_with($muster, '/')) {
                if (str_starts_with($relativ, $muster)) {
                    return true;
                }

                continue;
            }

            if ($relativ === $muster) {
                return true;
            }
        }

        return false;
    }

    private function schreibprobe(string $ordner): bool
    {
        if (!is_dir($ordner)) {
            return false;
        }

        $probe = $ordner . '/.foyer-schreibprobe';
        $ok    = @file_put_contents($probe, 'x') !== false;

        @unlink($probe);

        return $ok;
    }
}
