-- Der Kalender blickt ein halbes Jahr voraus statt vier Wochen.
--
-- Seit er nur noch belegte Tage zeigt, kostet ein weites Fenster keinen Platz
-- mehr — es bringt nur mehr Inhalt. Vier Wochen waren die richtige Groesse
-- fuer ein Wochenraster, in dem jeder Tag eine Zelle bekam.
--
-- Geaendert wird nur, wer noch auf der alten Vorgabe steht. Wer die Werte
-- selbst gesetzt hat, behaelt sie: eine Migration darf eine Entscheidung
-- nicht ueberschreiben, nur weil sie eine neue Vorgabe mitbringt.
--
-- Wiederholbar: der zweite Lauf findet die alten Werte nicht mehr.

UPDATE config SET value = '180' WHERE name = 'kalender_tage'   AND value = '28';
UPDATE config SET value = '200' WHERE name = 'kalender_je_typ' AND value = '60';

INSERT IGNORE INTO config (name, value) VALUES
    ('kalender_tage',   '180'),
    ('kalender_je_typ', '200');
