-- Verworfene Folgen.
--
-- Die Liste der pausierten Eintraege ist eine Auskunft: sie zeigt, was fehlt
-- und trotzdem nicht gesucht wird. Bei einer Serie, von der nur die letzte
-- Staffel gewollt ist, stehen dort schnell zwei Dutzend Zeilen, die nie
-- weniger werden — und «Aufgeben» half nicht, weil aufgegeben ja der Zustand
-- war.
--
-- «monitored = 0» heisst «wird nicht gesucht». Das ist etwas anderes als «ich
-- will davon nichts mehr hoeren»: das erste ist ein Schalter, den man wieder
-- umlegt, das zweite eine Entscheidung. Beides in eine Spalte zu legen hiesse,
-- die Auskunft zu verlieren, welche der beiden gemeint war.
--
-- Loeschen der Zeilen waere kein Ersatz: `RefreshMetadata` legt die Folgen
-- beim naechsten Lauf wieder an, und zwar ueberwacht.
ALTER TABLE media_unit
    ADD COLUMN verworfen TINYINT(1) NOT NULL DEFAULT 0 AFTER monitored;

-- Die Spalte gab es seit dem Grundschema und niemand las sie. Sie bekommt
-- jetzt die Bedeutung «diese Staffel ist raus»: neue Folgen, die spaeter
-- dazukommen, landen dann gleich als verworfen statt als gewollt.
UPDATE media_group SET monitored = 1 WHERE monitored IS NULL;

CREATE INDEX ix_unit_verworfen ON media_unit (item_id, verworfen);
