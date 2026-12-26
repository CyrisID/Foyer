<?php

declare(strict_types=1);

namespace App\Plex;

use App\Core\Database;

/**
 * Bindet eine Plex-Anmeldung an den Browser, der sie begonnen hat.
 *
 * plex.tv gibt jeder Anmeldung eine Nummer und zaehlt sie hoch. Bis 0.8.46
 * stand nur diese Nummer im Keks: wer die eines anderen eintrug, der sich
 * gerade anmeldete, kam als dieser herein. Jetzt steht ein Siegel daneben, das
 * nur Foyer ausstellen kann. Was plex.tv gefragt wird, bleibt dasselbe.
 */
final class PinSiegel
{
    private const SCHLUESSEL = 'anmelde_schluessel';

    public function __construct(private readonly Database $database)
    {
    }

    public function keks(int $pinId): string
    {
        return $pinId . '.' . $this->siegel($pinId);
    }

    /** Die Nummer aus dem Keks, oder 0, wenn das Siegel fehlt oder nicht passt. */
    public function nummer(string $keks): int
    {
        [$nummer, $siegel] = explode('.', $keks, 2) + ['', ''];
        $pinId = (int) $nummer;

        return $pinId > 0 && $siegel !== '' && hash_equals($this->siegel($pinId), $siegel) ? $pinId : 0;
    }

    private function siegel(int $pinId): string
    {
        $schluessel = $this->schluessel();

        if ($schluessel === '') {
            // Melden sich zwei gleichzeitig zum ersten Mal an, gilt fuer beide
            // der Schluessel, der zuerst da war.
            $this->database->execute(
                "INSERT INTO config (name, value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE value = IF(COALESCE(value, '') = '', VALUES(value), value)",
                [self::SCHLUESSEL, bin2hex(random_bytes(32))]
            );
            $schluessel = $this->schluessel();
        }

        return hash_hmac('sha256', 'plex-pin:' . $pinId, $schluessel);
    }

    private function schluessel(): string
    {
        return (string) $this->database->scalar('SELECT value FROM config WHERE name = ?', [self::SCHLUESSEL]);
    }
}
