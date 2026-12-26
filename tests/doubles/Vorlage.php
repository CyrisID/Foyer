<?php

declare(strict_types=1);

namespace App\Testing;

/**
 * Die Skripte der Seiten stehen in public/assets/js. Prüfungen auf ihren
 * Inhalt lesen eine Vorlage oder Seite deshalb samt der Skripte, die sie
 * einbindet.
 */
final class Vorlage
{
    public static function lesen(string $pfad): string
    {
        return self::mitSkripten((string) file_get_contents($pfad));
    }

    public static function mitSkripten(string $text): string
    {
        preg_match_all('~/assets/js/([a-z0-9-]+\.js)~', $text, $treffer);

        foreach (array_unique($treffer[1]) as $datei) {
            $text .= "\n" . (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/' . $datei);
        }

        return $text;
    }
}
