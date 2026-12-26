<?php

declare(strict_types=1);

namespace App\Task\Handler;

/**
 * Ein Import, der nicht noch einmal versucht werden muss.
 *
 * Die meisten Importfehler sind voruebergehend: eine Datei ist noch in
 * Benutzung, ein Laufwerk kurz weg, ein Ordner noch nicht fertig geschrieben.
 * Dafuer ist der Hinweis richtig — beim naechsten Lauf klappt es vielleicht.
 *
 * Manche sind es nicht. Ist der Ablageordner geloescht, kommt er nicht wieder,
 * und Foyer schriebe sonst jede Minute denselben Hinweis an dieselbe Zeile.
 * Diese Ausnahme sagt: hier wartet nichts mehr, behandle es wie einen
 * gescheiterten Download.
 */
final class EndgueltigGescheitert extends \RuntimeException
{
}
