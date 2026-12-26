<?php

declare(strict_types=1);

namespace App\Plex;

use App\Core\HttpClientInterface;
use App\Core\Logger;

/**
 * Der Plex-Server im eigenen Netz.
 *
 * Foyer braucht davon wenig: die Liste der Bibliotheken samt ihrer Ordner, und
 * den Anstoß, einen bestimmten Ordner neu einzulesen. Alles Weitere, was Plex
 * kann, geht Foyer nichts an.
 */
final class PlexServerClient
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly PlexSettings $einstellungen,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Die Bibliotheken des Servers samt der Ordner, die sie umfassen.
     *
     * @return list<array{key:string, titel:string, art:string, ordner:list<string>}>
     */
    public function bibliotheken(): array
    {
        $antwort = $this->anfrage('library/sections');
        $liste   = [];

        foreach ($antwort['MediaContainer']['Directory'] ?? [] as $bereich) {
            $ordner = [];

            foreach ($bereich['Location'] ?? [] as $ort) {
                $ordner[] = (string) ($ort['path'] ?? '');
            }

            $liste[] = [
                'key'    => (string) ($bereich['key'] ?? ''),
                'titel'  => (string) ($bereich['title'] ?? ''),
                'art'    => (string) ($bereich['type'] ?? ''),
                'ordner' => array_values(array_filter($ordner)),
            ];
        }

        return $liste;
    }

    /** Kennung des Servers. Sie unterscheidet ihn von fremden Servern. */
    public function machineId(): string
    {
        return (string) ($this->anfrage('identity')['MediaContainer']['machineIdentifier'] ?? '');
    }

    /** Kurzer Verbindungstest für die Einstellungen. */
    public function test(): string
    {
        $anzahl = count($this->bibliotheken());

        return sprintf('Verbindung steht, %d %s gefunden.', $anzahl, $anzahl === 1 ? 'Bibliothek' : 'Bibliotheken');
    }

    /**
     * Bittet Plex, einen Ordner neu einzulesen.
     *
     * Ohne den Pfad würde Plex die ganze Bibliothek durchsuchen, was bei
     * grossen Beständen Minuten dauert. Mit Pfad sieht es nur dort nach.
     */
    public function ordnerAuffrischen(string $bibliothek, string $pfad): void
    {
        $antwort = $this->http->get(
            $this->einstellungen->url("library/sections/$bibliothek/refresh"),
            ['path' => $this->einstellungen->uebersetze($pfad), 'X-Plex-Token' => $this->einstellungen->token],
            ['Accept: application/json']
        );

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("Plex antwortete mit HTTP {$antwort->status}.");
        }
    }

    /**
     * Frischt für die übergebenen Ordner die jeweils passende Bibliothek auf.
     *
     * Zugeordnet wird über den längsten übereinstimmenden Anfang: liegen
     * mehrere Bibliotheken ineinander, gewinnt die genauere. Je Bibliothek
     * wird nur einmal angestossen, auch wenn zehn Dateien hineingekommen sind.
     *
     * @param list<string> $pfade
     * @return int Anzahl der angestossenen Bibliotheken
     */
    public function auffrischen(array $pfade): int
    {
        if ($pfade === []) {
            return 0;
        }

        $bibliotheken = $this->bibliotheken();
        $anzustossen  = [];

        foreach (array_unique($pfade) as $pfad) {
            $treffer = $this->passendeBibliothek($bibliotheken, $pfad);

            if ($treffer === null) {
                $this->logger->debug("Zu $pfad gibt es keine Plex-Bibliothek.");
                continue;
            }

            // Je Bibliothek genügt der oberste gemeinsame Ordner.
            $anzustossen[$treffer['key']] ??= $pfad;
        }

        $angestossen = 0;

        foreach ($anzustossen as $key => $pfad) {
            try {
                $this->ordnerAuffrischen((string) $key, $pfad);
                $angestossen++;
            } catch (\Throwable $fehler) {
                $this->logger->warn("Plex-Bibliothek $key nicht angestossen: " . $fehler->getMessage());
            }
        }

        return $angestossen;
    }

    /**
     * @param list<array{key:string, titel:string, art:string, ordner:list<string>}> $bibliotheken
     * @return array{key:string, titel:string, art:string, ordner:list<string>}|null
     */
    private function passendeBibliothek(array $bibliotheken, string $pfad): ?array
    {
        $gesucht = strtolower(str_replace('\\', '/', $this->einstellungen->uebersetze($pfad)));
        $beste   = null;
        $laenge  = 0;

        foreach ($bibliotheken as $bibliothek) {
            foreach ($bibliothek['ordner'] as $ordner) {
                $ort = strtolower(rtrim(str_replace('\\', '/', $ordner), '/'));

                if ($ort !== '' && str_starts_with($gesucht, $ort) && strlen($ort) > $laenge) {
                    $beste  = $bibliothek;
                    $laenge = strlen($ort);
                }
            }
        }

        return $beste;
    }

    /** @return array<string, mixed> */
    private function anfrage(string $pfad): array
    {
        if (!$this->einstellungen->serverErreichbar()) {
            throw new \RuntimeException('Es sind weder Server noch Merkmal hinterlegt.');
        }

        $antwort = $this->http->get(
            $this->einstellungen->url($pfad),
            ['X-Plex-Token' => $this->einstellungen->token],
            ['Accept: application/json']
        );

        if ($antwort->status === 401) {
            throw new \RuntimeException('Plex hat das Merkmal abgelehnt.');
        }

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("Plex antwortete mit HTTP {$antwort->status}.");
        }

        return $antwort->json();
    }
}
