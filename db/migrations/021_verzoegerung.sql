-- Eine Zeile fuer die Verzoegerung.
--
-- Der Mechanismus dahinter gibt es seit dem Grundschema: ein angenommenes
-- Release wird zurueckgehalten, bis die Frist abgelaufen ist, damit in der
-- Zwischenzeit noch eine bessere Fassung erscheinen kann. Nur konnte man ihn
-- nie einstellen — die Tabelle war leer, und ohne Zeile war die Frist null.
--
-- Angelegt wird sie mit null Minuten, also unveraendertem Verhalten. Wer
-- warten will, sagt es unter Einstellungen.

INSERT INTO delay_profile (usenet_delay, bypass_if_highest_quality, `order`)
SELECT 0, 1, 1 WHERE NOT EXISTS (SELECT 1 FROM delay_profile);
