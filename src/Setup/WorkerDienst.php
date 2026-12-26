<?php

declare(strict_types=1);

namespace App\Setup;

/**
 * Startet der Worker-Dienst dasselbe PHP wie Foyer selbst?
 *
 * Der Dienst (NSSM, Name FoyerWorker) traegt den Pfad zu php.exe fest ein.
 * Liegt ein neues PHP in einem neuen Ordner, laeuft die Weboberflaeche damit
 * weiter, der Dienst aber zeigt auf das alte. Solange der Worker laeuft,
 * faellt das nicht auf. Beim naechsten Neustart, spaetestens nach dem
 * naechsten Paketupdate, startet er nicht mehr, und Foyer steht still, ohne
 * dass irgendwo eine Meldung erscheint.
 *
 * Geprueft wird beim Update, im Browser wie mit bin/update.php. Umgestellt
 * wird nicht: der Anwendungspool hat keine Rechte am Dienst, und wer sie ihm
 * gibt, laesst jeden, der Foyer uebernimmt, Programme mit den Rechten des
 * Dienstes starten. Die Meldung nennt den Befehl zum Umstellen.
 *
 * Der Befehl ruft nssm.exe mit dem Pfad auf, unter dem der Dienst es
 * startet. Ein blosses «nssm» fand weder die Eingabeaufforderung noch
 * PowerShell: NSSM liegt meist irgendwo, nur nicht im Suchpfad.
 */
final class WorkerDienst
{
    public const NAME = 'FoyerWorker';

    /** @var \Closure(): ?string */
    private \Closure $anwendung;

    /** @var \Closure(string): bool */
    private \Closure $gibtEs;

    /** @var \Closure(string): ?string */
    private \Closure $version;

    /** @var \Closure(): ?string */
    private \Closure $nssm;

    private ?string $nssmPfad = null;

    private bool $nssmGelesen = false;

    /**
     * Die drei Zugriffe auf das System lassen sich fuer Tests ersetzen.
     *
     * @param (\Closure(): ?string)|null       $anwendung Der eingetragene Pfad zu php.exe; null, wenn
     *                                                    es den Dienst nicht gibt. Wirft, wenn er sich
     *                                                    nicht lesen laesst.
     * @param (\Closure(string): bool)|null    $gibtEs    Liegt unter dem Pfad eine Datei?
     * @param (\Closure(string): ?string)|null $version   Die PHP-Version eines php.exe; null, wenn es
     *                                                    nicht startet.
     * @param (\Closure(): ?string)|null       $nssm      Der Pfad zu nssm.exe, mit dem der Dienst
     *                                                    startet; null, wenn er sich nicht lesen laesst.
     */
    public function __construct(
        private readonly string $phpBinary = PHP_BINARY,
        private readonly string $phpVersion = PHP_VERSION,
        private readonly bool $windows = PHP_OS_FAMILY === 'Windows',
        ?\Closure $anwendung = null,
        ?\Closure $gibtEs = null,
        ?\Closure $version = null,
        ?\Closure $nssm = null,
    ) {
        $this->anwendung = $anwendung ?? static fn (): ?string => self::ausDerRegistrierung();
        $this->gibtEs    = $gibtEs ?? static fn (string $pfad): bool => is_file($pfad);
        $this->version   = $version ?? static fn (string $exe): ?string => self::versionVon($exe);
        $this->nssm      = $nssm ?? static fn (): ?string => self::nssmAusDerRegistrierung();
    }

    /**
     * @return array{ok: bool, text: string}|null null, wenn es nichts zu pruefen gibt: kein
     *         Windows, oder kein Dienst dieses Namens
     */
    public function pruefe(): ?array
    {
        if (!$this->windows) {
            return null;
        }

        try {
            $eingetragen = ($this->anwendung)();
        } catch (\Throwable $fehler) {
            return ['ok' => false, 'text' => sprintf(
                "Den Worker-Dienst %s konnte das Update nicht lesen (%s). Ob er PHP %s startet wie dieses "
                . "Update, zeigt %s:\n%s",
                self::NAME,
                $fehler->getMessage(),
                $this->phpVersion,
                $this->wo(),
                $this->nssmBefehl('get ' . self::NAME . ' Application')
            )];
        }

        if ($eingetragen === null) {
            return null;
        }

        if (!($this->gibtEs)($eingetragen)) {
            return ['ok' => false, 'text' => sprintf(
                'Der Worker-Dienst %s startet %s, das gibt es nicht mehr. So läuft er nicht. %s',
                self::NAME,
                $eingetragen,
                $this->umstellen()
            )];
        }

        $version = ($this->version)($eingetragen);

        if ($version === null) {
            return ['ok' => false, 'text' => sprintf(
                'Der Worker-Dienst %s startet %s, das lässt sich nicht ausführen. %s',
                self::NAME,
                $eingetragen,
                $this->umstellen()
            )];
        }

        if ($version !== $this->phpVersion) {
            return ['ok' => false, 'text' => sprintf(
                'Der Worker-Dienst %s startet PHP %s (%s), dieses Update läuft mit PHP %s. %s',
                self::NAME,
                $version,
                $eingetragen,
                $this->phpVersion,
                $this->umstellen()
            )];
        }

        return ['ok' => true, 'text' => sprintf(
            'Der Worker-Dienst %s startet PHP %s, wie dieses Update.',
            self::NAME,
            $version
        )];
    }

    /**
     * Der Wert «Application» aus der Ausgabe von «reg query».
     *
     * NSSM legt ihn als REG_EXPAND_SZ an; reg.exe gibt Umgebungsvariablen
     * darin unaufgeloest aus.
     */
    public static function ausRegAusgabe(string $ausgabe): ?string
    {
        if (preg_match('/^\s*Application\s+REG_(?:EXPAND_)?SZ\s+(.+?)\s*$/mi', $ausgabe, $treffer) !== 1) {
            return null;
        }

        return self::aufgeloest($treffer[1]);
    }

    /**
     * Der Pfad zu nssm.exe aus dem Wert «ImagePath» des Dienstes.
     *
     * Dort steht das Programm, das Windows fuer den Dienst startet: bei einem
     * NSSM-Dienst nssm.exe selbst, mit Leerzeichen im Pfad in Anfuehrungszeichen.
     */
    public static function ausImagePath(string $ausgabe): ?string
    {
        if (preg_match('/^\s*ImagePath\s+REG_(?:EXPAND_)?SZ\s+(.+?)\s*$/mi', $ausgabe, $treffer) !== 1) {
            return null;
        }

        $wert = trim($treffer[1]);

        if (str_starts_with($wert, '"')) {
            $ende = strpos($wert, '"', 1);
            $wert = $ende === false ? substr($wert, 1) : substr($wert, 1, $ende - 1);
        } elseif (preg_match('/^(.+?\.exe)(?:\s|$)/i', $wert, $programm) === 1) {
            $wert = $programm[1];
        }

        $wert = self::aufgeloest(trim($wert));

        return $wert === '' ? null : $wert;
    }

    /** Umgebungsvariablen wie %SystemRoot% aufgeloest; unbekannte bleiben stehen. */
    private static function aufgeloest(string $wert): string
    {
        return (string) preg_replace_callback(
            '/%([^%]+)%/',
            static fn (array $name): string => (string) (getenv($name[1]) ?: $name[0]),
            $wert
        );
    }

    /** Der Befehl zum Umstellen, mit dem php.exe neben dem PHP, das gerade laeuft. */
    private function umstellen(): string
    {
        // Unter IIS ist PHP_BINARY das php-cgi.exe. Der Dienst braucht das
        // php.exe daneben; der Worker verweigert php-cgi.exe.
        $ordner = (string) preg_replace('/[\\\\\/][^\\\\\/]*$/', '', $this->phpBinary);
        $ziel   = $ordner === '' ? null : $ordner . '\\php.exe';

        $php    = $ziel === null || !($this->gibtEs)($ziel) ? null : $ziel;

        // Jeder Befehl auf einer eigenen Zeile und ohne Satzzeichen dahinter:
        // ein mitkopiertes Komma landete sonst im Pfad.
        return sprintf(
            "Umstellen%s %s:\n%s\n%s",
            $php === null ? ' auf das php.exe von PHP ' . $this->phpVersion . ',' : '',
            $this->wo(),
            $this->nssmBefehl(sprintf('set %s Application "%s"', self::NAME, $php ?? '<Pfad zu php.exe>')),
            $this->nssmBefehl('restart ' . self::NAME)
        );
    }

    /**
     * Wo die Befehle laufen. Steht ein Leerzeichen im Pfad zu nssm.exe, braucht
     * er Anfuehrungszeichen, und so gestartet versteht ihn nur cmd; PowerShell
     * verlangte ein & davor, das wiederum cmd nicht kennt.
     */
    private function wo(): string
    {
        $nssm = $this->nssmPfad();

        if ($nssm === null) {
            return 'als Administrator (liegt nssm nicht im Suchpfad, mit dem vollen Pfad zu nssm.exe)';
        }

        return str_contains($nssm, ' ')
            ? 'als Administrator in der Eingabeaufforderung (cmd), nicht in PowerShell'
            : 'als Administrator, in der Eingabeaufforderung oder in PowerShell';
    }

    private function nssmBefehl(string $argumente): string
    {
        $nssm = $this->nssmPfad();

        return match (true) {
            $nssm === null            => 'nssm',
            str_contains($nssm, ' ') => '"' . $nssm . '"',
            default                   => $nssm,
        } . ' ' . $argumente;
    }

    private function nssmPfad(): ?string
    {
        if (!$this->nssmGelesen) {
            $this->nssmGelesen = true;

            try {
                $this->nssmPfad = ($this->nssm)();
            } catch (\Throwable) {
                $this->nssmPfad = null;
            }
        }

        return $this->nssmPfad;
    }

    /** nssm.exe, wie der Dienst es startet; null, wenn sich das nicht lesen laesst. */
    private static function nssmAusDerRegistrierung(): ?string
    {
        $system = rtrim((string) (getenv('SystemRoot') ?: 'C:\\Windows'), '\\') . '\\System32\\';

        [$code, $ausgabe] = self::rufe([
            $system . 'reg.exe', 'query',
            'HKLM\\SYSTEM\\CurrentControlSet\\Services\\' . self::NAME, '/v', 'ImagePath',
        ]);

        return $code === 0 ? self::ausImagePath($ausgabe) : null;
    }

    /** Liest den eingetragenen Pfad; null, wenn es den Dienst nicht gibt. */
    private static function ausDerRegistrierung(): ?string
    {
        $system = rtrim((string) (getenv('SystemRoot') ?: 'C:\\Windows'), '\\') . '\\System32\\';

        // 1060: diesen Dienst gibt es nicht. Dann ist nichts zu pruefen.
        [$code] = self::rufe([$system . 'sc.exe', 'query', self::NAME]);

        if ($code === 1060) {
            return null;
        }

        [$code, $ausgabe] = self::rufe([
            $system . 'reg.exe', 'query',
            'HKLM\\SYSTEM\\CurrentControlSet\\Services\\' . self::NAME . '\\Parameters', '/v', 'Application',
        ]);

        $pfad = $code === 0 ? self::ausRegAusgabe($ausgabe) : null;

        if ($pfad === null) {
            $zeile = trim(strtok(trim($ausgabe), "\r\n") ?: '');

            throw new \RuntimeException($zeile !== '' ? $zeile : "reg.exe endete mit $code");
        }

        return $pfad;
    }

    /** PHP_VERSION eines php.exe, ohne php.ini gestartet: so stoert keine Startwarnung die Ausgabe. */
    private static function versionVon(string $exe): ?string
    {
        [$code, $ausgabe] = self::rufe([$exe, '-n', '-r', 'echo PHP_VERSION;']);
        $ausgabe = trim($ausgabe);

        return $code === 0 && preg_match('/^\d+\.\d+\.\d+\S*$/', $ausgabe) === 1 ? $ausgabe : null;
    }

    /**
     * Ruft ein Programm auf, ohne Shell, und liefert Rueckgabewert und Ausgabe.
     *
     * Die Ausgabe von sc.exe und reg.exe steht in der OEM-Codepage der
     * Konsole; ohne Umwandlung kaemen Umlaute in Pfaden verdreht an.
     *
     * @param list<string> $befehl
     * @return array{0: int, 1: string}
     */
    private static function rufe(array $befehl): array
    {
        $prozess = @proc_open($befehl, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $roehren);

        if (!is_resource($prozess)) {
            return [-1, ''];
        }

        // Nacheinander lesen genuegt: alle drei Programme schreiben nur ein
        // paar Zeilen, keins fuellt eine Roehre, waehrend die andere wartet.
        fclose($roehren[0]);
        $ausgabe = (string) stream_get_contents($roehren[1]) . (string) stream_get_contents($roehren[2]);
        fclose($roehren[1]);
        fclose($roehren[2]);
        $code = proc_close($prozess);

        if (function_exists('sapi_windows_cp_conv') && function_exists('sapi_windows_cp_get')) {
            $umgewandelt = @sapi_windows_cp_conv(sapi_windows_cp_get('oem'), 65001, $ausgabe);
            $ausgabe     = is_string($umgewandelt) ? $umgewandelt : $ausgabe;
        }

        return [$code, $ausgabe];
    }
}
