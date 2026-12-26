<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Zugriff auf die Datei config/config.php und auf die Tabelle config.
 * Dateiwerte sind statisch, Datenbankwerte werden zur Laufzeit geaendert.
 */
final class Config
{
    /** @var array<string, mixed> */
    private array $file;

    /** @var array<string, ?string>|null */
    private ?array $db = null;

    public function __construct(private readonly Database $database, string $configPath)
    {
        if (!is_file($configPath)) {
            throw new \RuntimeException(
                'Keine Konfiguration gefunden. Kopiere config/config.php.dist nach config/config.php.'
            );
        }

        $this->file = require $configPath;
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->file;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    public function setting(string $name, ?string $default = null): ?string
    {
        return $this->geladen()[$name] ?? $default;
    }

    public function settingBool(string $name, bool $default = false): bool
    {
        $value = $this->setting($name);

        return $value === null ? $default : in_array($value, ['1', 'true', 'yes'], true);
    }

    public function settingInt(string $name, int $default = 0): int
    {
        $value = $this->setting($name);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    public function saveSetting(string $name, string $value): void
    {
        // Erst laden, dann eintragen. Ohne den Aufruf entstuende beim Speichern
        // ein Zwischenspeicher mit genau einem Eintrag, und jede spaetere
        // Abfrage in derselben Anfrage lieferte fuer alles Uebrige den
        // Vorgabewert, obwohl die Werte in der Datenbank stehen.
        $this->geladen();

        $this->database->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$name, $value]
        );

        $this->db[$name] = $value;
    }

    /**
     * Entfernt eine Einstellung, in der Tabelle und im Zwischenspeicher.
     *
     * Vorher loeschten Aufgaben ihre Vermerke mit einem DELETE am
     * Zwischenspeicher vorbei. Im Worker, der dieselbe Config den ganzen Tag
     * benutzt, stand der Vermerk danach weiter im Speicher: ein zweiter
     * Ausfall des Download-Clients wurde nicht mehr gemeldet, ein zweites
     * Pausieren nicht mehr aufgehoben.
     */
    public function loeschen(string $name): void
    {
        $this->database->execute('DELETE FROM config WHERE name = ?', [$name]);

        if ($this->db !== null) {
            unset($this->db[$name]);
        }
    }

    /**
     * Liest die Einstellungen beim naechsten Zugriff neu.
     *
     * Fuer den Worker: er laeuft bis zu einen Tag und haette sonst bis zu
     * seinem Neustart mit dem Stand gearbeitet, den er beim Start vorfand —
     * ein neuer Papierkorb, eine geaenderte Kennwortliste oder Protokollstufe
     * aus der Oberflaeche griffen erst am naechsten Tag.
     */
    public function neuLaden(): void
    {
        $this->db = null;
    }

    /** @return array<string, string> */
    private function geladen(): array
    {
        if ($this->db !== null) {
            return $this->db;
        }

        $this->db = $this->database->keyValue('SELECT name, value FROM config');

        // Die Protokollstufe kommt gleich mit. Der Logger hat keine Config —
        // er wird an Stellen erzeugt, die keine haben — und muesste sie sonst
        // selbst nachschlagen, also eine Abfrage mehr je Ablauf. Hier liegt
        // sie ohnehin schon vor.
        Logger::setzeSchwelle($this->db['log_level'] ?? null);

        return $this->db;
    }
}
