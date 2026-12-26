<?php

declare(strict_types=1);

namespace App\Web;

/**
 * Ein Objekt, das erst entsteht, wenn es gebraucht wird.
 *
 * Der Front-Controller legte fuer jede Anfrage alle acht Controller an — und
 * damit vierzehn Klassen mit zusammen ueber sechstausend Zeilen, die PHP laden
 * und verknuepfen muss, auch wenn nur einer davon antwortet. Die Oberflaeche
 * fragt /api/activity alle paar Sekunden ab; jede dieser Anfragen trug das
 * mit. Ueber diese Huelle entsteht der Controller beim ersten Aufruf einer
 * seiner Methoden, und nur dieser eine.
 *
 * Als Routenziel taugt sie trotzdem: [$huelle, 'index'] ist aufrufbar, weil
 * __call jede Methode annimmt.
 */
final class BeiBedarf
{
    private ?object $ziel = null;

    /** @param \Closure(): object $erzeugen */
    public function __construct(private readonly \Closure $erzeugen)
    {
    }

    /** @param list<mixed> $argumente */
    public function __call(string $methode, array $argumente): mixed
    {
        return ($this->ziel ??= ($this->erzeugen)())->$methode(...$argumente);
    }
}
