-- Was bei der letzten Suche herauskam.
--
-- «In Bearbeitung» sagte bisher nur, DASS etwas fehlt. Warum es nicht
-- weitergeht, stand hoechstens im Protokoll auf der Debug-Stufe — und war nach
-- ein paar Stunden herausgerollt. Wer nachsehen wollte, warum eine Folge seit
-- Tagen liegt, hatte keine Antwort.
--
-- Gespeichert wird das Ergebnis der letzten Suche je Einheit: wie viele
-- Releases ueberhaupt zu sehen waren und was gegen sie sprach. Das steht
-- ohnehin fest, wenn der Lauf entscheidet; es wurde nur weggeworfen.

ALTER TABLE media_unit
    ADD COLUMN last_search_found  SMALLINT UNSIGNED NULL
        COMMENT 'Wie viele Releases die letzte Suche gesehen hat',
    ADD COLUMN last_search_reason VARCHAR(255) NULL
        COMMENT 'Warum keines davon genommen wurde';
