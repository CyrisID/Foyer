<?php

declare(strict_types=1);

namespace App\Metadata;

/**
 * Die Quelle kennt den Eintrag nicht (TMDB antwortet mit 404).
 *
 * Eine eigene Klasse, weil der Fall anders zu behandeln ist als eine Stoerung:
 * eine veraltete Kennung sagt nichts darueber, ob die Quelle gerade
 * erreichbar ist. Die Detailseite legte nach jedem Fehlschlag zehn Minuten
 * Pause bei TMDB ein; mit einer einzigen veralteten Kennung kamen dann auch
 * alle anderen Filme ohne Angaben aus.
 */
final class EintragUnbekannt extends \RuntimeException
{
}
