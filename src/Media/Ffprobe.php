<?php

declare(strict_types=1);

namespace App\Media;

/**
 * Findet ffprobe und prueft, ob das Gefundene auch wirklich ffprobe ist.
 *
 * Gesucht wird an vier Orten, in dieser Reihenfolge: der eingetragene Pfad aus
 * den Einstellungen, die Umgebungsvariable FFPROBE, der Ordner tools neben dem
 * Programm, und zuletzt der Suchpfad. Der eingetragene Pfad steht vorn, damit
 * eine ausdrueckliche Angabe alles andere schlaegt.
 *
 * Ohne ffprobe laeuft Foyer vollstaendig; es fehlen dann nur die Angaben zu
 * Codec, Aufloesung und Tonspuren einer importierten Datei.
 */
final class Ffprobe
{
    public function __construct(
        private readonly string $rootPath,
        private readonly string $eingetragen = '',
    ) {
    }

    /**
     * Mit dem Pfad aus den Einstellungen, sonst dem aus config.php.
     *
     * Den zweiten traegt der Installer ein. Bis 0.8.12 las ihn nur «Medien-
     * angaben auffrischen», und auch das nur, solange die Einstellung nie
     * gespeichert worden war: ein leeres Feld zaehlte als Angabe. Import und
     * Scan kannten ihn gar nicht. Jetzt suchen alle drei an denselben Orten.
     */
    public static function nachEinstellung(string $rootPath, \App\Core\Config $config): self
    {
        $eingetragen = trim((string) $config->setting('ffprobe_path', ''));

        return new self(
            $rootPath,
            $eingetragen !== '' ? $eingetragen : trim((string) $config->get('paths.ffprobe', ''))
        );
    }

    /** Der Pfad, oder null, wenn nichts gefunden wurde. */
    public function pfad(): ?string
    {
        foreach ($this->kandidaten() as $kandidat) {
            if ($kandidat !== '' && is_file($kandidat)) {
                return $kandidat;
            }
        }

        return null;
    }

    /**
     * Alle Orte, an denen gesucht wird, in der Reihenfolge der Suche.
     *
     * Wird in der Oberflaeche angezeigt: wer ffprobe nicht findet, soll sehen,
     * wo Foyer nachgesehen hat, statt raten zu muessen.
     *
     * @return list<string>
     */
    public function kandidaten(): array
    {
        $windows = DIRECTORY_SEPARATOR === '\\';
        $name    = $windows ? 'ffprobe.exe' : 'ffprobe';

        $orte = [
            trim($this->eingetragen),
            (string) getenv('FFPROBE'),
            $this->rootPath . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . $name,
        ];

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $teil) {
            if (trim($teil) !== '') {
                $orte[] = rtrim($teil, '/\\') . DIRECTORY_SEPARATOR . $name;
            }
        }

        // Ein eingetragener Ordner statt einer Datei ist ein haeufiger
        // Irrtum. Statt zu meckern wird der Dateiname angehaengt.
        if ($this->eingetragen !== '' && is_dir($this->eingetragen)) {
            array_unshift($orte, rtrim($this->eingetragen, '/\\') . DIRECTORY_SEPARATOR . $name);
        }

        return array_values(array_unique(array_filter($orte)));
    }

    /**
     * Ruft das Gefundene auf und sieht nach, ob es sich als ffmpeg-Werkzeug
     * ausweist. Eine vorhandene Datei ist noch kein Beweis; unter dem Namen
     * koennte alles Moegliche liegen.
     *
     * @return array{ok:bool, meldung:string, pfad:?string, version:?string}
     */
    public function pruefe(): array
    {
        $pfad = $this->pfad();

        if ($pfad === null) {
            return [
                'ok'      => false,
                'pfad'    => null,
                'version' => null,
                'meldung' => 'Nicht gefunden. Gesucht wurde an ' . count($this->kandidaten()) . ' Orten.',
            ];
        }

        if (!$this->darfAufrufen()) {
            return [
                'ok'      => false,
                'pfad'    => $pfad,
                'version' => null,
                'meldung' => 'Die Datei liegt da, lässt sich von hier aus aber nicht aufrufen: '
                    . 'proc_open ist in der php.ini abgeschaltet.',
            ];
        }

        $ausgabe = $this->rufAuf($pfad, ['-version']);

        if ($ausgabe === null) {
            return [
                'ok'      => false,
                'pfad'    => $pfad,
                'version' => null,
                'meldung' => 'Die Datei liess sich nicht ausführen. Meist fehlt dem Anwendungspool '
                    . 'das Ausführungsrecht auf dem Ordner.',
            ];
        }

        if (!preg_match('/^ffprobe version (\S+)/m', $ausgabe, $treffer)) {
            return [
                'ok'      => false,
                'pfad'    => $pfad,
                'version' => null,
                'meldung' => 'Die Datei antwortet, weist sich aber nicht als ffprobe aus.',
            ];
        }

        // Ein eingetragener Pfad, der ins Leere zeigt, darf nicht stillschweigend
        // uebergangen werden. Die Suche laeuft zwar weiter und findet vielleicht
        // etwas anderes, aber wer einen Pfad eintraegt, will wissen, ob er
        // gegriffen hat.
        $eigen = trim($this->eingetragen);

        if ($eigen !== '' && !str_starts_with($pfad, rtrim($eigen, '/\\'))) {
            return [
                'ok'      => true,
                'pfad'    => $pfad,
                'version' => $treffer[1],
                'meldung' => sprintf(
                    'ffprobe %s gefunden, allerdings unter %s. Der eingetragene Pfad «%s» führt ins Leere.',
                    $treffer[1], $pfad, $eigen
                ),
            ];
        }

        return [
            'ok'      => true,
            'pfad'    => $pfad,
            'version' => $treffer[1],
            'meldung' => 'ffprobe ' . $treffer[1] . ' unter ' . $pfad,
        ];
    }

    public function darfAufrufen(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }

        $abgeschaltet = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('proc_open', $abgeschaltet, true);
    }

    /**
     * Ruft das Programm auf und gibt seine Ausgabe zurueck.
     *
     * Bewusst ueber proc_open statt shell_exec: so wandern die Argumente nicht
     * durch die Kommandozeile der Shell, und ein Dateiname mit Leerzeichen oder
     * Anfuehrungszeichen kann nichts anrichten.
     *
     * @param list<string> $argumente
     */
    public function rufAuf(string $programm, array $argumente, int $sekunden = 20): ?string
    {
        if (!$this->darfAufrufen()) {
            return null;
        }

        $prozess = @proc_open(
            [$programm, ...$argumente],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $roehren
        );

        if (!is_resource($prozess)) {
            return null;
        }

        stream_set_blocking($roehren[1], false);
        stream_set_blocking($roehren[2], false);

        $ausgabe = '';
        $ende    = microtime(true) + $sekunden;

        while (microtime(true) < $ende) {
            $ausgabe .= (string) stream_get_contents($roehren[1]);
            $ausgabe .= (string) stream_get_contents($roehren[2]);

            $stand = proc_get_status($prozess);

            if (!$stand['running']) {
                break;
            }

            usleep(20_000);
        }

        $ausgabe .= (string) stream_get_contents($roehren[1]);
        $ausgabe .= (string) stream_get_contents($roehren[2]);

        foreach ($roehren as $roehre) {
            fclose($roehre);
        }

        // Haengt es noch, wird es abgeraeumt: ein stehengebliebenes ffprobe
        // haelt sonst eine Datei fest, die Foyer verschieben will.
        if (proc_get_status($prozess)['running'] ?? false) {
            proc_terminate($prozess);
        }

        proc_close($prozess);

        return $ausgabe === '' ? null : $ausgabe;
    }
}
