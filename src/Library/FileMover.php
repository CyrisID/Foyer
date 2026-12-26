<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Config;
use App\Core\Logger;

/**
 * Bewegt Dateien in die Bibliothek und raeumt ersetzte Dateien weg.
 *
 * Bei Usenet wird verschoben, nicht verlinkt: der Ablageordner des
 * Download-Clients ist Durchgangsstation, niemand seedet daraus weiter. Einen
 * zweiten Weg ueber Verknuepfungen, wie ihn Torrents verlangen wuerden, gibt
 * es deshalb nicht.
 */
final class FileMover
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Der volle Pfad einer Datei aus dem Ordner ihres Eintrags und dem
     * gespeicherten relativen Pfad (media_file.relative_path).
     *
     * Der relative Pfad steht immer relativ zum Ordner des Eintrags, nie zum
     * Wurzelordner; gespeichert wird er mit Schraegstrich. Null, wenn der
     * Eintrag keinen Ordner hat.
     */
    public static function dateipfad(string $ordner, string $relativ): ?string
    {
        if (trim($ordner) === '') {
            return null;
        }

        return rtrim($ordner, '/\\') . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativ, '/\\'));
    }

    /**
     * Verschiebt eine Datei an ihren Platz und legt fehlende Ordner an.
     *
     * Scheitert es, sagt die Ausnahme warum (Importhindernis): Zielordner
     * nicht anlegbar, zu wenig Platz, Datei in Benutzung. Bisher stand dort
     * nur «konnte nicht kopiert werden», und der Import wartete auf gut Glueck
     * eine halbe Stunde.
     *
     * @return string der tatsaechliche Zielpfad, gegebenenfalls mit Zusatz
     */
    public function moveIntoLibrary(string $source, string $target): string
    {
        $directory = dirname($target);

        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw $this->zielHindernis($directory);
        }

        $target = $this->avoidCollision($source, $target);
        $groesse = (int) @filesize($source);

        // Ueber Laufwerksgrenzen wird kopiert, und dafuer muss Platz sein.
        // Nachgesehen wird vorher: eine Kopie, die bei 40 von 60 Gigabyte an
        // der vollen Platte scheitert, hat bis dahin auch Plex und dem
        // Download-Client den Platz genommen.
        if (!self::gleichesLaufwerk($source, $directory)) {
            $frei = @disk_free_space($directory);

            if ($frei !== false && $groesse > 0 && $frei < \App\Download\Wiedervorlage::mitPolster($groesse)) {
                throw $this->platzHindernis($directory, $groesse, (int) $frei);
            }
        }

        // Innerhalb desselben Laufwerks ist rename() sofort fertig und
        // unteilbar. Ueber Laufwerksgrenzen hinweg scheitert es unter Linux,
        // dann bleibt nur kopieren und loeschen.
        if (@rename($source, $target)) {
            return $target;
        }

        if (!self::lesbar($source)) {
            throw new Importhindernis(
                sprintf('Die Datei %s ist in Benutzung und lässt sich nicht verschieben.', basename($source)),
                Importhindernis::BELEGT,
                $source
            );
        }

        if (!@copy($source, $target)) {
            // Eine abgebrochene Kopie bliebe sonst halb im Regal liegen, und
            // der naechste Scan hielte sie fuer einen Film.
            @unlink($target);

            throw $this->kopierHindernis($directory, $groesse, $target);
        }

        clearstatcache(true, $target);

        if (filesize($target) !== filesize($source)) {
            @unlink($target);

            throw $this->kopierHindernis($directory, $groesse, $target, 'Die Kopie ist unvollständig und wurde wieder entfernt.');
        }

        if (!@unlink($source)) {
            $this->logger->warn("Quelldatei $source konnte nach dem Kopieren nicht entfernt werden.");
        }

        return $target;
    }

    /**
     * Legt eine Datei dorthin zurueck, wo sie herkam.
     *
     * Fuer den Fall, dass nach dem Verschieben etwas schiefgeht: dann soll der
     * naechste Versuch die Datei im Ablageordner finden und nicht vor einem
     * leeren Ordner stehen, waehrend sie unverbucht im Regal liegt.
     */
    public function zuruecklegen(string $jetzt, string $vorher): bool
    {
        if (!is_file($jetzt)) {
            return false;
        }

        $ordner = dirname($vorher);

        if (!is_dir($ordner) && !@mkdir($ordner, 0o775, true) && !is_dir($ordner)) {
            return false;
        }

        if (@rename($jetzt, $vorher)) {
            return true;
        }

        if (@copy($jetzt, $vorher) && filesize($vorher) === filesize($jetzt)) {
            @unlink($jetzt);

            return true;
        }

        @unlink($vorher);
        $this->logger->warn("$jetzt liess sich nicht nach $vorher zurücklegen.");

        return false;
    }

    /**
     * Liegen beide Pfade auf demselben Laufwerk?
     *
     * Unter Windows ueber den Laufwerksbuchstaben oder die Freigabe; ein
     * Vergleich ueber stat() ist dort nicht verlaesslich. Anderswo ueber die
     * Geraetenummer. Im Zweifel «nein»: dann wird vorher der Platz geprueft,
     * und das schadet nicht.
     */
    public static function gleichesLaufwerk(string $a, string $b): bool
    {
        $wurzel = static function (string $pfad): ?string {
            $pfad = str_replace('/', '\\', $pfad);

            if (preg_match('/^([A-Za-z]:)/', $pfad, $m) === 1) {
                return strtoupper($m[1]);
            }

            if (preg_match('/^\\\\\\\\([^\\\\]+)\\\\([^\\\\]+)/', $pfad, $m) === 1) {
                return strtoupper('\\\\' . $m[1] . '\\' . $m[2]);
            }

            return null;
        };

        $wa = $wurzel($a);
        $wb = $wurzel($b);

        if ($wa !== null || $wb !== null) {
            return $wa === $wb;
        }

        $sa = @stat($a);
        $sb = @stat($b);

        return $sa !== false && $sb !== false && $sa['dev'] === $sb['dev'];
    }

    /**
     * Ist der Pfad ein Laufwerk (D:\), eine Freigabe (\\nas\filme) oder «/»?
     *
     * Hoeher geht es von dort nicht: dirname() machte aus einer Freigabe
     * «\\nas» und dann «\», und das ist unter Windows die Wurzel des
     * aktuellen Laufwerks, also etwas ganz anderes.
     */
    public static function istWurzel(string $pfad): bool
    {
        $pfad = rtrim(str_replace('/', '\\', $pfad), '\\');

        return $pfad === ''
            || preg_match('/^[A-Za-z]:$/', $pfad) === 1
            || preg_match('/^\\\\\\\\[^\\\\]+\\\\[^\\\\]+$/', $pfad) === 1;
    }

    /** Laesst sich die Datei lesen? Unter Windows nicht, solange sie jemand exklusiv offen haelt. */
    private static function lesbar(string $pfad): bool
    {
        $griff = @fopen($pfad, 'rb');

        if ($griff === false) {
            return false;
        }

        fclose($griff);

        return true;
    }

    /** Warum sich der Zielordner nicht anlegen liess. */
    private function zielHindernis(string $ordner): Importhindernis
    {
        // Der naechste vorhandene Ordner darueber sagt, ob das Laufwerk fehlt
        // oder nur das Recht, darin etwas anzulegen. Gesucht wird hoechstens
        // bis zum Laufwerk oder zur Freigabe: ueber «\\nas\filme» laege sonst
        // «\», die Wurzel des eigenen Laufwerks, und die gibt es immer.
        $vorhanden = $ordner;

        while (!is_dir($vorhanden) && !self::istWurzel($vorhanden)) {
            $hoeher = dirname($vorhanden);

            if ($hoeher === $vorhanden) {
                break;
            }

            $vorhanden = $hoeher;
        }

        if (!is_dir($vorhanden)) {
            // Vermerkt wird das fehlende Laufwerk, nicht der Zielordner: den
            // legt erst der Import an, und auf ihn wartete die Wiedervorlage
            // vergeblich. Ein vorhandenes Laufwerk (D:\) dagegen ist kein
            // Zeichen fuer «getrennt», nur fuer fehlende Rechte darunter.
            return new Importhindernis(
                sprintf('Der Zielordner %s ist nicht erreichbar (Laufwerk getrennt oder Netzfreigabe weg).', $ordner),
                Importhindernis::ZIEL,
                $vorhanden
            );
        }

        // Darf Foyer darueber schreiben, liegt es am Namen selbst: Zeichen,
        // die das Dateisystem nicht nimmt, oder ein Pfad ueber der Grenze von
        // Windows. Dann hilft kein Recht, sondern nur ein anderer Name.
        if (\App\Download\Wiedervorlage::beschreibbar($vorhanden)) {
            return new Importhindernis(
                sprintf(
                    'Der Zielordner %s lässt sich nicht anlegen, obwohl Foyer in %s schreiben darf. '
                    . 'Ist der Name ungültig oder der Pfad mit %d Zeichen zu lang?',
                    $ordner,
                    $vorhanden,
                    mb_strlen($ordner)
                ),
                Importhindernis::ZIEL,
                $vorhanden
            );
        }

        return new Importhindernis(
            sprintf('Der Zielordner %s lässt sich nicht anlegen: in %s darf Foyer nicht schreiben.', $ordner, $vorhanden),
            Importhindernis::ZIEL,
            $vorhanden
        );
    }

    private function platzHindernis(string $ordner, int $groesse, int $frei): Importhindernis
    {
        $noetig = \App\Download\Wiedervorlage::mitPolster($groesse);

        return new Importhindernis(
            sprintf(
                'Auf %s ist zu wenig Platz: frei %s, nötig %s.',
                $ordner,
                Importhindernis::groesse($frei),
                Importhindernis::groesse($noetig)
            ),
            Importhindernis::PLATZ,
            $ordner,
            $noetig
        );
    }

    /** Warum eine Kopie scheiterte: Platz, Rechte, oder etwas Unbekanntes. */
    private function kopierHindernis(string $ordner, int $groesse, string $ziel, string $satz = ''): Importhindernis
    {
        $frei = @disk_free_space($ordner);

        if ($frei !== false && $groesse > 0 && $frei < \App\Download\Wiedervorlage::mitPolster($groesse)) {
            return $this->platzHindernis($ordner, $groesse, (int) $frei);
        }

        if (!\App\Download\Wiedervorlage::beschreibbar($ordner)) {
            return new Importhindernis(
                sprintf('In %s darf Foyer nicht schreiben.', $ordner),
                Importhindernis::ZIEL,
                $ordner
            );
        }

        return new Importhindernis(
            trim(($satz !== '' ? $satz . ' ' : '') . sprintf('Die Datei konnte nicht nach %s kopiert werden.', $ziel)),
            Importhindernis::FEHLER
        );
    }

    /**
     * Raeumt eine Datei aus der Bibliothek.
     *
     * Gibt zurueck, ob sie wirklich weg ist — und das ist der Punkt.
     *
     * Frueher war das ein `void` mit einer Warnung im Protokoll. Der Aufrufer
     * loeschte anschliessend die Datenbankzeile, ob es geklappt hatte oder
     * nicht. Unter Windows scheitert `unlink` regelmaessig, solange Plex die
     * Datei offen haelt: die Zeile war weg, die Datei lag noch da, und der
     * naechste Bibliotheksscan las sie wieder ein — als waere sie neu. So
     * kamen Dateien zurueck, die die Sprachpruefung schon verworfen hatte.
     *
     * Ohne eingestellten Papierkorb wird zuerst neben der Datei geraeumt:
     * ein Ordner «.papierkorb» im selben Verzeichnis. Der Punkt davor haelt
     * ihn aus dem Scan heraus, und dieselbe Platte heisst, dass `rename`
     * genuegt — das gelingt unter Windows auch dann noch, wenn `unlink` an
     * einem offenen Griff scheitert.
     */
    public function discard(string $path, ?string $name = null): bool
    {
        if (!is_file($path)) {
            return true;
        }

        $bin = trim((string) $this->config->setting('recycle_bin_path', ''));

        $ziele = $bin === ''
            ? [dirname($path) . DIRECTORY_SEPARATOR . '.papierkorb']
            : [rtrim($bin, '/\\'), dirname($path) . DIRECTORY_SEPARATOR . '.papierkorb'];

        foreach ($ziele as $wohin) {
            $destination = $wohin . DIRECTORY_SEPARATOR . date('Y-m-d');

            if (!is_dir($destination) && !@mkdir($destination, 0o775, true) && !is_dir($destination)) {
                continue;
            }

            // Mit dem Namen, unter dem die Datei im Regal stand: eine fuer den
            // Austausch beiseitegelegte Datei traegt einen Zusatz, den im
            // Papierkorb niemand wiedererkennt.
            $target = $this->avoidCollision($path, $destination . DIRECTORY_SEPARATOR . ($name ?? basename($path)));

            if (@rename($path, $target)) {
                return true;
            }
        }

        // Letzter Versuch. Er scheitert genau dann, wenn ein anderes Programm
        // die Datei offen haelt — und dann ist es wichtig, das zu melden.
        if (@unlink($path)) {
            return true;
        }

        $this->logger->warn(sprintf(
            '%s konnte weder in den Papierkorb verschoben noch gelöscht werden. '
            . 'Die Datei bleibt liegen; der Eintrag wird deshalb nicht entfernt.',
            $path
        ));

        return false;
    }

    /** Loescht den Ablageordner eines abgeschlossenen Downloads. */
    public function removeDownloadFolder(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        // Was jetzt noch an Videodateien im Ordner liegt, wurde nicht
        // uebernommen. Bisher ging es mit dem Ordner endgueltig verloren, auch
        // ein echter Film. Jetzt kommt es zuerst in den Papierkorb; Samples
        // ausgenommen. Geht das nicht, bleibt der ganze Ordner stehen.
        if (!$this->videoresteRetten($path)) {
            $this->logger->warn(sprintf(
                'Im Ablageordner %s liegen Videodateien, die nicht übernommen wurden und sich nicht '
                . 'in den Papierkorb verschieben ließen. Der Ordner bleibt stehen.',
                $path
            ));

            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($path);
    }

    /**
     * Verschiebt die Videodateien eines Ablageordners in den Papierkorb, nach
     * Datum abgelegt wie jeder andere Eintrag dort. Nur in den eingestellten
     * Papierkorb: der Ausweichordner «.papierkorb» laege im Ablageordner und
     * verschwaende mit ihm.
     */
    private function videoresteRetten(string $ordner): bool
    {
        $scanner = new FileScanner();
        $reste   = [];

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($ordner, \FilesystemIterator::SKIP_DOTS)
        ) as $eintrag) {
            if ($eintrag->isFile() && $scanner->isVideo($eintrag->getFilename())
                && !FileScanner::heisstSample($eintrag->getFilename())) {
                $reste[] = $eintrag->getPathname();
            }
        }

        if ($reste === []) {
            return true;
        }

        $korb = trim((string) $this->config->setting('recycle_bin_path', ''));

        if ($korb === '') {
            return false;
        }

        $ziel = rtrim($korb, '/\\') . DIRECTORY_SEPARATOR . date('Y-m-d');

        if (!is_dir($ziel) && !@mkdir($ziel, 0o775, true) && !is_dir($ziel)) {
            return false;
        }

        foreach ($reste as $datei) {
            $wohin = $this->avoidCollision($datei, $ziel . DIRECTORY_SEPARATOR . basename($datei));

            if (!@rename($datei, $wohin) && !(@copy($datei, $wohin) && @unlink($datei))) {
                return false;
            }

            $this->logger->warn(sprintf(
                '%s lag nach dem Import noch im Ablageordner und liegt jetzt im Papierkorb: %s',
                basename($datei),
                $wohin
            ));
        }

        return true;
    }

    /**
     * Verhindert, dass eine bestehende Datei ueberschrieben wird. Gleiche Datei
     * am selben Ort kommt vor, wenn ein Import wiederholt wird.
     */
    private function avoidCollision(string $source, string $target): string
    {
        if (!is_file($target) || realpath($source) === realpath($target)) {
            return $target;
        }

        $directory = dirname($target);
        $extension = pathinfo($target, PATHINFO_EXTENSION);
        $stem      = pathinfo($target, PATHINFO_FILENAME);

        for ($i = 2; $i < 100; $i++) {
            $candidate = $directory . DIRECTORY_SEPARATOR . "$stem ($i).$extension";

            if (!is_file($candidate)) {
                $this->logger->warn("$target existiert bereits, Datei wird als " . basename($candidate) . ' abgelegt.');

                return $candidate;
            }
        }

        throw new \RuntimeException("Zu viele gleichnamige Dateien neben $target.");
    }
}
