<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Logger;

/**
 * Packt aus, was der Download-Client liegengelassen hat.
 *
 * NZBGet entpackt die oberste Ebene. Steckt darin ein weiteres Archiv — und
 * bei manchen Releases stecken drei ineinander —, bleibt es liegen. Der
 * Auftrag gilt trotzdem als erfolgreich, denn entpackt wurde ja etwas. Im
 * Ordner liegt dann eine Kette von Unterordnern und ganz unten ein «.r00», an
 * das niemand mehr herangegangen ist:
 *
 *   complete\filme\INSURG~1.X26\E49662~1\E49662~1\E49662~1\INSURG~1.X26\...r00
 *
 * Foyer meldete daraufhin «keine Videodatei» — richtig beobachtet, aber die
 * falsche Schlussfolgerung: die Datei ist da, sie ist nur noch verpackt.
 *
 * Dieser Schritt geht deshalb dem Client hinterher. Er sucht Archive, packt
 * sie aus, sucht erneut — hoechstens ein paar Runden tief, denn irgendwann ist
 * es kein Release mehr, sondern eine Falle.
 */
final class Entpacker
{
    /** Mehr Ebenen hat kein ehrliches Release. */
    private const MAX_EBENEN = 4;

    /** Was als Archiv gilt: das erste Teil eines Satzes, nicht jedes Teil. */
    private const ERSTES_TEIL = '/\.(?:part0*1\.rar|rar|7z|zip)$/i';

    /** Und was zu einem Satz gehoert, aber nicht allein entpackt wird. */
    private const FOLGETEIL = '/\.(?:r\d{2,3}|part\d+\.rar|z\d{2,3})$/i';

    /** Scheiterte ein Versuch am Schreiben (Platte voll, keine Rechte)? */
    private bool $schreibfehler = false;

    public function __construct(
        private readonly string $unrar,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Das unrar, mit dem gearbeitet wird: das eingestellte, sonst eines an den
     * ueblichen Orten. Leer, wenn es keines gibt.
     *
     * Bis 0.8.12 hiess eine leere Einstellung «nichts versuchen». NZBGet
     * bringt unrar aber mit, und ohne den Pfad blieb jedes Release mit
     * verschachtelten Archiven liegen, obwohl das Werkzeug auf derselben
     * Platte lag.
     */
    public static function finde(string $eingestellt): string
    {
        $eingestellt = trim($eingestellt, " \t\"");

        if ($eingestellt !== '') {
            return is_file($eingestellt) ? $eingestellt : '';
        }

        $orte = ['/usr/bin/unrar', '/usr/local/bin/unrar'];

        foreach ([getenv('ProgramFiles'), getenv('ProgramFiles(x86)'), getenv('ProgramW6432')] as $programme) {
            if (!is_string($programme) || $programme === '') {
                continue;
            }

            array_push(
                $orte,
                $programme . '\\NZBGet\\unrar.exe',
                $programme . '\\WinRAR\\UnRAR.exe',
                $programme . '\\SABnzbd\\win\\unrar\\x64\\UnRAR.exe',
                $programme . '\\SABnzbd\\win\\unrar\\UnRAR.exe',
            );
        }

        foreach ($orte as $ort) {
            if (is_file($ort)) {
                return $ort;
            }
        }

        return '';
    }

    /**
     * Steht ein Entpacker zur Verfuegung?
     *
     * Ohne ihn wird nichts versucht und nichts versprochen.
     */
    public function bereit(): bool
    {
        return $this->unrar !== '' && is_file($this->unrar);
    }

    /** Liegen im Ordner noch Archive? */
    public function hatArchive(string $ordner): bool
    {
        return is_dir($ordner) && $this->archive($ordner) !== [];
    }

    /**
     * Scheiterte das Auspacken am Schreiben?
     *
     * unrar meldet das mit eigenen Ausgangscodes (5 Schreibfehler, 9 Datei
     * nicht anlegbar). Dann ist nicht das Archiv kaputt, sondern die Platte
     * voll oder der Ordner gesperrt, und ein Ersatz-Release haette dasselbe
     * Problem.
     */
    public function scheiterteAmSchreiben(): bool
    {
        return $this->schreibfehler;
    }

    /**
     * Alles auspacken, was im Ordner noch verpackt ist.
     *
     * @param list<string> $kennwoerter In dieser Reihenfolge probiert
     * @return int Wie viele Archive ausgepackt wurden
     */
    public function auspacken(string $ordner, array $kennwoerter = []): int
    {
        // Je Ordner neu: ein Entpacker dient einem ganzen Importlauf.
        $this->schreibfehler = false;

        if (!$this->bereit() || !is_dir($ordner)) {
            return 0;
        }

        $ausgepackt = 0;

        for ($ebene = 1; $ebene <= self::MAX_EBENEN; $ebene++) {
            $archive = $this->archive($ordner);

            if ($archive === []) {
                break;
            }

            $inDieserRunde = 0;

            foreach ($archive as $archiv) {
                if ($this->entpacke($archiv, $kennwoerter)) {
                    $ausgepackt++;
                    $inDieserRunde++;
                }
            }

            // Keine Runde ohne Fortschritt: sonst dreht sich die Schleife an
            // einem Archiv fest, das sich nicht oeffnen laesst.
            if ($inDieserRunde === 0) {
                break;
            }
        }

        return $ausgepackt;
    }

    /**
     * Die Archive im Ordner, rekursiv — aber nur die ersten Teile.
     *
     * «film.part02.rar» allein auszupacken bringt nichts und wirft nur einen
     * Fehler; unrar findet die Folgeteile von selbst, wenn es beim ersten
     * anfaengt.
     *
     * @return list<string>
     */
    private function archive(string $ordner): array
    {
        $gefunden = [];

        $lauf = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($ordner, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($lauf as $datei) {
            if (!$datei instanceof \SplFileInfo || !$datei->isFile()) {
                continue;
            }

            $pfad = $datei->getPathname();

            if (preg_match(self::FOLGETEIL, $pfad) === 1
                && preg_match('/\.part0*1\.rar$/i', $pfad) !== 1
            ) {
                continue;
            }

            if (preg_match(self::ERSTES_TEIL, $pfad) === 1) {
                $gefunden[] = $pfad;
            }
        }

        // Ein «.r00»-Satz ohne «.rar» kommt vor, wenn die Hauptdatei anders
        // heisst. Dann ist das «.r00» der Anfang, den wir nehmen muessen.
        if ($gefunden === []) {
            foreach ($lauf as $datei) {
                if ($datei instanceof \SplFileInfo
                    && $datei->isFile()
                    && preg_match('/\.r00$/i', $datei->getPathname()) === 1
                ) {
                    $gefunden[] = $datei->getPathname();
                }
            }
        }

        sort($gefunden);

        return $gefunden;
    }

    /**
     * Ein Archiv auspacken — neben sich selbst, nicht irgendwohin.
     *
     * @param list<string> $kennwoerter
     */
    private function entpacke(string $archiv, array $kennwoerter): bool
    {
        $ziel = dirname($archiv);

        // Erst ohne Kennwort: die meisten Archive brauchen keins, und ein
        // falsches Kennwort kostet nur Zeit.
        foreach (array_merge([null], $kennwoerter) as $kennwort) {
            $code = $this->rufeAuf($archiv, $ziel, $kennwort);

            if ($code === 5 || $code === 9) {
                $this->schreibfehler = true;
                $this->logger->warn(sprintf(
                    '%s liess sich nicht auspacken: unrar konnte nicht schreiben (Platte voll oder keine Rechte).',
                    basename($archiv)
                ));

                return false;
            }

            if ($code === 0) {
                $this->logger->info(sprintf(
                    'Nachentpackt: %s%s',
                    basename($archiv),
                    $kennwort === null ? '' : ' (mit Kennwort)'
                ));

                // Das Archiv selbst weg: sonst findet die naechste Runde es
                // wieder und packt es ein zweites Mal aus.
                $this->raeumeSatz($archiv);

                return true;
            }
        }

        $this->logger->warn(sprintf(
            '%s liess sich nicht auspacken — falsches oder fehlendes Kennwort?',
            basename($archiv)
        ));

        return false;
    }

    /**
     * Ruft unrar auf und gibt dessen Ausgangscode zurueck.
     *
     * Ueber proc_open mit einer Liste von Argumenten, wie beim Aufruf von
     * ffprobe: so gehen Pfad und Kennwort unveraendert an das Programm. Bis
     * 0.8.18 lief der Aufruf als Befehlszeile durch die Shell, mit
     * escapeshellarg(). Unter Windows ersetzt diese Funktion «%», «!» und «"»
     * durch Leerzeichen: ein Kennwort mit einem dieser Zeichen kam veraendert
     * an und passte nie, und ein Ordner wie «Hallo Welt!» wurde nicht gefunden.
     * Gemeldet wurde beides als «falsches oder fehlendes Kennwort».
     *
     * Die Ausgabe von unrar wird nicht gebraucht und geht ins Leere; ueber
     * eine Leitung muesste sie laufend abgeholt werden, sonst bliebe unrar bei
     * einem grossen Archiv an der vollen Leitung stehen. Die Eingabe kommt
     * ebenfalls aus dem Leeren: fragt unrar doch einmal nach, bekommt es
     * sofort das Ende der Eingabe statt ewig zu warten.
     *
     * Laesst sich proc_open nicht benutzen, bleibt der alte Weg.
     */
    private function rufeAuf(string $archiv, string $ziel, ?string $kennwort): int
    {
        $argumente = $this->argumente($archiv, $ziel, $kennwort);

        if (function_exists('proc_open')) {
            $leer    = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
            $prozess = @proc_open(
                [$this->unrar, ...$argumente],
                [0 => ['file', $leer, 'r'], 1 => ['file', $leer, 'w'], 2 => ['file', $leer, 'w']],
                $leitungen
            );

            if (is_resource($prozess)) {
                $code = proc_close($prozess);

                // -1 ist kein Ausgangscode von unrar, sondern «liess sich
                // nicht feststellen». Dann lieber noch einmal auf dem alten
                // Weg, als ein gelungenes Auspacken fuer gescheitert zu halten.
                if ($code >= 0) {
                    return $code;
                }
            }
        }

        $befehl = escapeshellarg($this->unrar) . ' '
            . implode(' ', array_map('escapeshellarg', $argumente)) . ' 2>&1';

        exec($befehl, $ausgabe, $code);

        return $code;
    }

    /**
     * Die Argumente, mit denen unrar ohne Rueckfragen arbeitet.
     *
     * @return list<string>
     */
    private function argumente(string $archiv, string $ziel, ?string $kennwort): array
    {
        // x    auspacken mit Pfaden
        // -o+  vorhandene Dateien ueberschreiben (nicht fragen)
        // -y   alle Rueckfragen mit ja beantworten
        // -p-  kein Kennwort anbieten und keins erfragen
        //
        // Ohne «-p-» bleibt unrar bei einem verschluesselten Archiv stehen und
        // wartet auf eine Eingabe, die nie kommt.
        return [
            'x',
            '-o+',
            '-y',
            $kennwort === null ? '-p-' : '-p' . $kennwort,
            $archiv,
            $ziel . DIRECTORY_SEPARATOR,
        ];
    }

    /**
     * Den ganzen Archivsatz entfernen, nicht nur die eine Datei.
     *
     * «film.part01.rar» ohne «part02» zurueckzulassen waere schlimmer als
     * beides zu behalten: der naechste Durchgang faende Reste und versuchte es
     * erneut.
     */
    private function raeumeSatz(string $archiv): void
    {
        $ordner = dirname($archiv);
        $basis  = preg_replace('/\.(?:part\d+\.rar|rar|r\d{2,3}|7z|zip|z\d{2,3})$/i', '', basename($archiv));

        foreach (glob($ordner . DIRECTORY_SEPARATOR . $basis . '.*') ?: [] as $teil) {
            if (preg_match(self::ERSTES_TEIL, $teil) === 1
                || preg_match(self::FOLGETEIL, $teil) === 1
            ) {
                @unlink($teil);
            }
        }
    }
}
