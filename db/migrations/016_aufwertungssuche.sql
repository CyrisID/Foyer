-- Die Aufwertungssuche.
--
-- Ein Rueckfallprofil holt die Notloesung, sobald die Wunschqualitaet nicht zu
-- bekommen ist. Damit ist der Eintrag versorgt, aber nicht fertig. Gesucht
-- wurde danach nie wieder: die gezielte Suche sieht nur Einheiten ohne Datei,
-- und der RSS-Abruf sieht nur, was gerade erscheint.
--
-- Einmal am Tag reicht dafuer. Was hier gesucht wird, ist bereits versorgt —
-- es eilt nicht, und jede Anfrage kostet den Indexer etwas.

INSERT INTO scheduled_task (name, interval_minutes)
VALUES ('SearchUpgrades', 1440)
ON DUPLICATE KEY UPDATE interval_minutes = interval_minutes;
