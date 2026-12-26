<?php

declare(strict_types=1);

namespace App\Core;

final class Logger
{
    /**
     * Die Stufen von leise nach laut. Was unter der eingestellten Schwelle
     * liegt, wird gar nicht erst geschrieben.
     */
    private const RANG = ['error' => 3, 'warn' => 2, 'info' => 1, 'debug' => 0];

    /**
     * Was die drei einstellbaren Stufen bedeuten.
     *
     * «Betrieb» ist fuer den Normalfall: nur, was schiefging. «Ausfuehrlich»
     * nimmt dazu, was Foyer getan hat — eingelesen, geholt, importiert. Und
     * «Debug» jede einzelne Abfrage samt Antwort; das ist zum Fehlersuchen da
     * und nicht zum Dauerbetrieb, weil es viele Zeilen sind.
     */
    public const STUFEN = [
        'betrieb'      => 'warn',
        'ausfuehrlich' => 'info',
        'debug'        => 'debug',
    ];

    /**
     * Einmal je Ablauf aus der Datenbank gelesen.
     *
     * Der Logger bekommt keine Config: er wird an Stellen erzeugt, die keine
     * haben, und eine Abfrage je Protokollzeile waere zu teuer. Deshalb hier
     * gemerkt und beim Speichern der Einstellung ausdruecklich neu gesetzt.
     */
    private static ?string $schwelle = null;

    public static function setzeSchwelle(?string $stufe): void
    {
        // Ohne Angabe gilt die mittlere Stufe. Nicht null: sonst schlaegt der
        // Logger bei jeder Zeile selbst nach, obwohl gerade jemand gesagt hat,
        // dass nichts eingestellt ist.
        self::$schwelle = self::STUFEN[(string) $stufe] ?? 'info';
    }

    public function __construct(
        private readonly Database $database,
        private readonly string $channel = 'app',
        private readonly bool $echoToStdout = false,
    ) {
    }

    public function forChannel(string $channel): self
    {
        return new self($this->database, $channel, $this->echoToStdout);
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->write('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warn(string $message, array $context = []): void
    {
        $this->write('warn', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** Ob eine Zeile dieser Stufe ueberhaupt geschrieben wird. */
    public function schreibt(string $level): bool
    {
        return (self::RANG[$level] ?? 1) >= (self::RANG[$this->aktuelleSchwelle()] ?? 1);
    }

    /**
     * Die geltende Schwelle.
     *
     * Der Logger schlaegt sie nicht selbst nach. Protokolliert wird in
     * Schleifen, und eine Abfrage je Zeile waere genau die Art von Kosten, die
     * spaeter niemand mehr findet. Gesetzt wird sie von Config, sobald die
     * Einstellungen ohnehin gelesen werden, und beim Speichern der Stufe. Wer
     * ohne Config protokolliert, bekommt die mittlere Stufe.
     */
    private function aktuelleSchwelle(): string
    {
        return self::$schwelle ?? 'info';
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if (!$this->schreibt($level)) {
            return;
        }

        if ($this->echoToStdout) {
            printf("[%s] %-5s %-12s %s%s", date('H:i:s'), strtoupper($level), $this->channel, $message, PHP_EOL);
        }

        // Ungueltiges UTF-8 ersetzen statt die Zeile zu verlieren: ein
        // Dateiname aus fremder Codierung liess das INSERT im strengen Modus
        // scheitern, und json_encode lieferte false, das die Pruefung auf
        // gueltiges JSON abwies. Die Zeile verschwand dann stumm, auch auf
        // der Stufe error.
        try {
            $this->database->insert('app_log', [
                'level'   => $level,
                'channel' => $this->channel,
                'message' => mb_scrub($message, 'UTF-8'),
                'context' => $context === [] ? null
                    : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        } catch (\Throwable) {
            // Protokollierung darf den Ablauf nie unterbrechen.
        }
    }
}
