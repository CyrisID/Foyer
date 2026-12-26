<?php

declare(strict_types=1);

namespace App\Indexer;

/**
 * Der Indexer verweigert den Zugang: Schluessel falsch, Konto gesperrt oder
 * ohne Rechte, Schnittstelle abgeschaltet.
 *
 * Das behebt sich nicht von selbst. Die Aufrufer legen ihn deshalb laenger
 * still als bei einer voruebergehenden Stoerung. Wer den Indexer in den
 * Einstellungen speichert, hebt die Stilllegung auf.
 */
final class IndexerAbgelehnt extends \RuntimeException
{
    /** Stufe fuer IndexerFactory::markFailure(): sechs Stunden. */
    public const STUFE = 6;
}
