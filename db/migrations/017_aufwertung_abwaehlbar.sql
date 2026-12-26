-- Aufwertung je Einheit abwaehlbar machen.
--
-- Nicht jede Fassung unter der Wunschqualitaet ist ein Mangel. Eine Sitcom von
-- 2007 gibt es nicht in 2160p, und Foyer wuerde sonst bis in alle Ewigkeit
-- jeden dritten Tag danach fragen — beim Indexer, der irgendwann abwinkt.
--
-- Die Datei bleibt, der Eintrag bleibt, nur die Suche nach etwas Besserem
-- hoert auf. Das ist ausdruecklich etwas anderes als «nicht ueberwacht»:
-- verschwindet die Datei, wird sie weiterhin gesucht.

ALTER TABLE media_unit
    ADD COLUMN upgrade_wanted TINYINT(1) NOT NULL DEFAULT 1
        COMMENT 'Ob nach einer besseren Fassung gesucht werden soll';
