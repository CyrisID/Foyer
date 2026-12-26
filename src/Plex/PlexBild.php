<?php

declare(strict_types=1);

namespace App\Plex;

/**
 * Was die Bildweitergabe von Plex darf — an einer Stelle fuer den Schnellweg
 * in public/index.php und fuer PlexController::bild().
 *
 * Bis 0.8.10 liess die Pruefung jeden Pfad auf dem Plex-Server durch, solange
 * er kein «..» enthielt, und reichte ihn mit dem Merkmal des Besitzers weiter —
 * an jeden Angemeldeten. «s:/accounts» oder «s:/status/sessions» lieferten
 * damit Konten und laufende Wiedergaben auch einem Antragsteller oder einem
 * Plex-Freund. Jetzt gehen nur noch Pfade durch, wie Plex sie in thumb und art
 * nennt, und hinaus geht nur, was tatsaechlich ein Bild ist.
 *
 * Pruefung, Breitenstufen und Ablage standen vorher doppelt, im Controller und
 * im Schnellweg. Eine Abweichung zwischen beiden haette die abgelegten Bilder
 * am Schnellweg vorbeigefuehrt; hier gibt es sie nur einmal.
 */
final class PlexBild
{
    /**
     * Bildpfade, wie Plex sie nennt: /library/metadata/101/thumb/1790038563,
     * …/art/…, …/role/2, Sammlungen unter /library/collections. Discover nennt
     * statt der Zahl eine Kennung aus Hexziffern.
     */
    private const MUSTER = '#^([sd]):(/library/(?:metadata|collections)/[A-Za-z0-9]{1,40}'
        . '/(?:thumb|art|banner|clearLogo|poster|role|composite)(?:/[A-Za-z0-9]{1,40})?)$#';

    /** Was als Bild hinausgeht. Kein SVG: das kann Skript enthalten. */
    private const TYPEN = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

    /**
     * Zerlegt «s:/library/…» in Herkunft und Pfad, oder null, wenn es kein
     * Bildpfad ist.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function pruefe(string $pfad): ?array
    {
        return preg_match(self::MUSTER, $pfad, $treffer) === 1 ? [$treffer[1], $treffer[2]] : null;
    }

    /**
     * Die Breite auf wenige Stufen gerundet. Sonst legte jede krumme Breite
     * eine eigene Fassung desselben Bildes ab.
     */
    public static function breite(int $breite): int
    {
        return match (true) {
            $breite <= 0   => 0,
            $breite <= 185 => 185,
            $breite <= 342 => 342,
            $breite <= 500 => 500,
            default        => 780,
        };
    }

    /** Wo die Fassung in dieser Breite abgelegt wird. */
    public static function ablage(string $wurzel, string $pfad, int $breite): string
    {
        $name = sha1($pfad . '|' . $breite);

        return $wurzel . '/var/cache/bilder/' . substr($name, 0, 2) . '/' . $name;
    }

    /**
     * Der Bildtyp nach dem Inhalt, oder null, wenn es keines ist.
     *
     * Bestimmt wird am Inhalt, nicht an der Angabe der Gegenstelle: eine
     * Fehlerseite kommt gern als «200» mit irgendeinem Typ.
     */
    public static function bildtyp(string $inhalt): ?string
    {
        if ($inhalt === '') {
            return null;
        }

        $typ = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($inhalt);

        return in_array($typ, self::TYPEN, true) ? $typ : null;
    }

    /**
     * Die Kopfzeilen fuer ein ausgeliefertes Bild.
     *
     * Plex haengt an seine Bildpfade einen Zeitstempel, der sich mit dem Bild
     * aendert. Ein Pfad damit benennt den Inhalt und darf ein Jahr gelten.
     */
    public static function kopf(string $inhalt, string $bildpfad, string $name, string $typ): void
    {
        header('Content-Type: ' . $typ);
        header('Content-Length: ' . strlen($inhalt));
        header('ETag: "' . $name . '"');
        header(preg_match('#/\d{6,}$#', $bildpfad) === 1
            ? 'Cache-Control: private, max-age=31536000, immutable'
            : 'Cache-Control: private, max-age=86400');
    }
}
