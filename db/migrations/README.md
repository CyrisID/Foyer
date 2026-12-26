# Migrationen

Dateien heissen `NNN_name.sql` und werden in dieser Reihenfolge angewendet.
Der Stand steht in `config.schema_version`.

## Eine Regel: jede Migration muss sich wiederholen lassen

Bricht eine Migration in der Mitte ab, bleiben die bereits ausgefuehrten
Anweisungen stehen, waehrend der Schemastand auf dem alten Wert bleibt. Beim
naechsten Versuch laeuft die Datei von vorn. Ohne `IF EXISTS` beziehungsweise
`IF NOT EXISTS` scheitert sie dann an ihrer eigenen ersten Anweisung und laesst
sich nur noch von Hand heilen.

Also durchgehend:

    ALTER TABLE t ADD COLUMN IF NOT EXISTS spalte ...;
    ALTER TABLE t ADD INDEX IF NOT EXISTS ix_... (...);
    ALTER TABLE t DROP INDEX IF EXISTS ix_...;
    ALTER TABLE t DROP COLUMN IF EXISTS spalte;
    INSERT IGNORE INTO config ...;
    DELETE FROM config WHERE name = '...';

Das ist MariaDB-Syntax. Foyer setzt MariaDB 10.6 oder neuer voraus.

## Eine Falle: nicht im selben ALTER wegnehmen und anlegen

    -- FALSCH: der Index verschwindet ersatzlos
    ALTER TABLE t DROP INDEX IF EXISTS ix, ADD INDEX IF NOT EXISTS ix (spalte);

    -- RICHTIG
    ALTER TABLE t DROP INDEX IF EXISTS ix;
    ALTER TABLE t ADD INDEX IF NOT EXISTS ix (spalte);

MariaDB wertet `IF NOT EXISTS` gegen den Zustand vor der Anweisung aus. Im
gemeinsamen ALTER gilt der Index dort noch als vorhanden, das Anlegen wird
stillschweigend uebersprungen, und uebrig bleibt gar nichts.

`bin/update.php` legt vor jeder Schemaaenderung eine Sicherung an. Sie ist der
Rueckweg, wenn eine Migration trotzdem stecken bleibt.
