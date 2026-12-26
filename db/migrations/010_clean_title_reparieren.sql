-- Bereinigte Titel nachziehen, die nach der alten Regel gebildet wurden.
--
-- Bis 0.29.0 gab es zwei Regeln fuer denselben Schluessel: der Abgleich
-- entfernte einen fuehrenden Artikel, das Anlegen eines Eintrags nicht.
-- «The A-Crew» lag als "theacrew" in der Tabelle und wurde als "acrew"
-- gesucht — der Griff nach einem Release scheiterte deshalb bei jedem Titel,
-- der mit a, an, the, der, die oder das beginnt.
--
-- Betroffen sind Eintraege, die ueber «Aufnehmen» oder die Plex-Merkliste
-- entstanden und deren Metadatenabgleich keinen Treffer hatte; mit Treffer
-- hat der Abgleich den Schluessel ohnehin neu geschrieben.
--
-- Wiederholbar: die WHERE-Bedingung vergleicht mit dem Sollwert, ein zweiter
-- Lauf trifft keine Zeile mehr.

UPDATE media_item
   SET clean_title = REGEXP_REPLACE(
           REGEXP_REPLACE(
               REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                   LOWER(title), 'ä', 'ae'), 'ö', 'oe'), 'ü', 'ue'), 'ß', 'ss'), '&', 'and'),
               '^(a|an|the|der|die|das)[[:space:]]+', ''),
           '[^a-z0-9]', '')
 WHERE clean_title <> REGEXP_REPLACE(
           REGEXP_REPLACE(
               REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(
                   LOWER(title), 'ä', 'ae'), 'ö', 'oe'), 'ü', 'ue'), 'ß', 'ss'), '&', 'and'),
               '^(a|an|the|der|die|das)[[:space:]]+', ''),
           '[^a-z0-9]', '');
