<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Einzige Stelle, an der die Programmversion steht. Der Updater vergleicht sie
 * mit dem Wert in der Datenbank und entscheidet daran, ob Migrationen anstehen.
 *
 * SCHEMA ist die hoechste Nummer unter db/migrations. Sie waechst unabhaengig
 * von der Programmversion, weil nicht jede Version das Schema anfasst.
 */
final class Version
{
    public const APP    = '0.8.50';
    public const SCHEMA = 47;

    /**
     * Wo der Quellcode liegt. Steht im User-Agent: Indexer lassen nur
     * Werkzeuge zu, die sie kennen, und pruefen dafuer den Quellcode.
     */
    public const QUELLE = 'https://github.com/CyrisID/Foyer';

    /** Anzeigename kommt aus der Datenbank, damit er jederzeit aenderbar bleibt. */
    public const DEFAULT_NAME = 'Foyer';
}
