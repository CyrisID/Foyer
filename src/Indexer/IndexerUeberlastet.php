<?php

declare(strict_types=1);

namespace App\Indexer;

/**
 * Der Indexer hat abgewinkt: zu viele Anfragen.
 *
 * Eigene Ausnahme, weil dieser Fall anders behandelt gehoert als ein Fehler.
 * Bei einem Fehler ist die Suche gelaufen und hat nichts ergeben; hier ist sie
 * gar nicht gelaufen. Wer beides gleich behandelt, merkt den Eintrag als
 * «erfolglos gesucht» vor und fragt tagelang nicht wieder — obwohl nie jemand
 * gefragt hat.
 */
final class IndexerUeberlastet extends \RuntimeException
{
}
