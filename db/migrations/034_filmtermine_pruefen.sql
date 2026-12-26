-- Filmtermine neu pruefen.
--
-- Der Kalender zeigte Wiederauffuehrungen als neue Filme: einen Film von 2010
-- als Heimkino, weil ein Sender ihn zeigt und in die Mediathek stellt. Seit
-- 0.8.7 prueft die Aufgabe UpcomingReleases jeden Termin, auch die schon
-- gemerkten. Damit das nicht bis zum naechsten
-- planmaessigen Lauf wartet, wird sie hier gleich faellig.
--
-- Wiederholbar: setzt nur einen Zeitstempel zurueck.
UPDATE scheduled_task SET last_run = NULL WHERE name = 'UpcomingReleases';
