-- Welche Kennwoerter fuer einen Auftrag schon versucht wurden.
--
-- Ein verschluesseltes Archiv laesst sich nicht auf Verdacht oeffnen: der
-- Client bekommt EIN Kennwort mit und meldet hinterher, ob es gepasst hat.
-- Wer eine Liste durchprobieren will, muss sich merken, was schon dran war —
-- sonst versucht der naechste Lauf wieder das erste.

ALTER TABLE queue_item
    ADD COLUMN tried_passwords TEXT NULL
        COMMENT 'JSON-Liste der bereits versuchten Kennwoerter';
