<?php

declare(strict_types=1);

namespace App\Setup;

use App\Core\Database;

/**
 * Erzeugt die Befehle, mit denen der Hintergrunddienst eingerichtet wird.
 *
 * Der Installer richtet ihn nicht selbst ein, und das mit Absicht: einen
 * Windows-Dienst anzulegen ist ein Eingriff mit Verwalterrechten, und der
 * Anwendungspool des Webservers soll die gar nicht haben. Was der Installer
 * kann, ist die Pfade herausfinden und daraus fertige Befehle bauen, die man
 * nur noch in eine Eingabeaufforderung kopiert.
 */
final class SetupAdvice
{
    public function __construct(
        private readonly string $rootPath,
        private readonly Requirements $requirements,
    ) {
    }

    public function istWindows(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    /** Der Programmpfad, wie ihn der Server sieht. */
    public function programmPfad(): string
    {
        return $this->istWindows()
            ? str_replace('/', '\\', $this->rootPath)
            : $this->rootPath;
    }

    public function phpPfad(): string
    {
        return $this->requirements->phpCliPfad()
            ?? ($this->istWindows() ? 'C:\\php\\php.exe' : '/usr/bin/php');
    }

    public function workerPfad(): string
    {
        return $this->programmPfad() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'worker.php';
    }

    /**
     * Der Dienst über NSSM. Das ist der empfohlene Weg: NSSM haelt den Prozess
     * am Leben, startet ihn nach einem Absturz neu und leitet die Ausgabe in
     * eine Datei.
     *
     * @return list<array{titel:string, befehl:string, erklaerung:string}>
     */
    public function dienstBefehle(): array
    {
        // Immer derselbe Name, auch bei umbenannter Instanz: unter ihm sucht
        // das Update den Dienst, um sein PHP zu pruefen (siehe WorkerDienst).
        $dienst  = WorkerDienst::NAME;
        $php     = $this->phpPfad();
        $worker  = self::nssmArgument($this->workerPfad());
        $wurzel  = $this->programmPfad();
        $protokoll = $wurzel . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'log'
            . DIRECTORY_SEPARATOR . 'worker.log';

        return [
            [
                'titel'      => 'Dienst anlegen',
                'befehl'     => "nssm install $dienst \"$php\" $worker",
                'erklaerung' => 'Legt den Dienst an und hinterlegt, was er starten soll.',
            ],
            [
                'titel'      => 'Arbeitsverzeichnis setzen',
                'befehl'     => "nssm set $dienst AppDirectory \"$wurzel\"",
                'erklaerung' => 'Ohne das findet der Worker seine Konfigurationsdatei nicht.',
            ],
            [
                'titel'      => 'Ausgabe mitschreiben',
                'befehl'     => "nssm set $dienst AppStdout \"$protokoll\"" . "\n"
                    . "nssm set $dienst AppStderr \"$protokoll\"",
                'erklaerung' => 'Damit sich nach einem Problem nachlesen lässt, was der Dienst gemacht hat.',
            ],
            [
                'titel'      => 'Nach einem Absturz neu starten',
                'befehl'     => "nssm set $dienst AppExit Default Restart" . "\n"
                    . "nssm set $dienst AppRestartDelay 10000",
                'erklaerung' => 'Zehn Sekunden Pause, damit ein wiederkehrender Fehler nicht zur Endlosschleife wird.',
            ],
            [
                'titel'      => 'Starten',
                'befehl'     => "nssm start $dienst",
                'erklaerung' => 'Danach sollte die Systemseite den Dienst innerhalb einer Minute als tätig zeigen.',
            ],
        ];
    }

    /**
     * Ein Argument fuer NSSM.
     *
     * Einfache Anfuehrungszeichen verbraucht die Eingabeaufforderung, NSSM
     * sieht sie nicht mehr. Aus «C:\Program Files\foyer» wuerden so zwei
     * Argumente, und der Dienst startete nie. Mit dreifachen kommt der Pfad
     * am Stueck an (https://nssm.cc/usage, «Quoting issues»).
     */
    public static function nssmArgument(string $pfad): string
    {
        return str_contains($pfad, ' ') ? '"""' . $pfad . '"""' : '"' . $pfad . '"';
    }

    /**
     * Der Weg ohne NSSM: die Aufgabenplanung ruft den Worker minuetlich auf,
     * er arbeitet die Warteschlange einmal ab und beendet sich.
     *
     * Langsamer und weniger robust, aber ohne Zusatzsoftware.
     */
    public function aufgabenplanungBefehl(string $instanzName = 'Foyer'): string
    {
        $name = preg_replace('/[^A-Za-z0-9]/', '', $instanzName) ?: 'Foyer';

        return sprintf(
            'schtasks /create /tn "%s Worker" /sc minute /mo 1 /ru SYSTEM ^' . "\n"
            . '  /tr "\\"%s\\" \\"%s\\" --once"',
            $name,
            $this->phpPfad(),
            $this->workerPfad()
        );
    }

    /** Unter Linux als systemd-Einheit. */
    public function systemdEinheit(string $instanzName = 'Foyer'): string
    {
        return <<<EINHEIT
            [Unit]
            Description=$instanzName Worker
            After=network.target mariadb.service

            [Service]
            Type=simple
            WorkingDirectory={$this->programmPfad()}
            ExecStart={$this->phpPfad()} {$this->workerPfad()}
            Restart=always
            RestartSec=10

            [Install]
            WantedBy=multi-user.target
            EINHEIT;
    }

    /**
     * Laeuft der Dienst? Erkennbar daran, dass in juengster Zeit ein Auftrag
     * bearbeitet wurde.
     *
     * @return array{laeuft:bool, meldung:string}
     */
    public function workerZustand(Database $database): array
    {
        try {
            $letzter = $database->scalar(
                "SELECT MAX(COALESCE(ended_at, started_at)) FROM command WHERE status <> 'queued'"
            );
        } catch (\Throwable) {
            return ['laeuft' => false, 'meldung' => 'Die Datenbank ist noch nicht bereit.'];
        }

        if ($letzter === null) {
            return ['laeuft' => false, 'meldung' => 'Der Dienst hat noch nie gearbeitet.'];
        }

        $minuten = (int) round(\App\Core\Uhr::vergangenSeit((string) $letzter) / 60);

        return $minuten <= 3
            ? ['laeuft' => true, 'meldung' => 'Der Dienst arbeitet.']
            : ['laeuft' => false, 'meldung' => "Zuletzt vor $minuten Minuten tätig gewesen."];
    }

    /**
     * Vergleicht die Uhr von PHP mit der der Datenbank.
     *
     * Sie muessen uebereinstimmen, sonst haelt der Zeitplaner seine Aufgaben
     * fuer gerade erst gelaufen und ruehrt sich stundenlang nicht. Foyer setzt
     * die Zeitzone der Verbindung beim Verbinden; diese Probe zeigt, dass es
     * gewirkt hat.
     *
     * @return array{stimmt:bool, php:string, datenbank:string, abweichung:int}
     */
    public function zeitprobe(Database $database): array
    {
        $datenbank = (string) $database->scalar('SELECT NOW()');

        // Wanduhr gegen Wanduhr, beide auf demselben Weg gelesen. Gegen
        // time() verglichen, meldete die Probe in der doppelten Stunde am
        // Ende der Sommerzeit eine Stunde Abweichung, die es nicht gab:
        // strtotime() deutet «02:30» dann als die spaetere der beiden.
        $abweichung = abs((int) strtotime($datenbank) - (int) strtotime(date('Y-m-d H:i:s')));

        return [
            'stimmt'     => $abweichung <= 60,
            'php'        => date('Y-m-d H:i:s') . ' (' . date_default_timezone_get() . ')',
            'datenbank'  => $datenbank,
            'abweichung' => $abweichung,
        ];
    }
}
