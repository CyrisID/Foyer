-- Die Reihe, zu der ein Film gehoert.
--
-- «Dorn», «Dorn: Part Two» und was noch kommt sind fuer TMDB eine collection.
-- Wer Teil eins im Bestand hat, will meistens auch die anderen — und ohne
-- diese Angabe muesste er selbst darauf kommen, dass es sie gibt.
--
-- Gespeichert wird nur die Zugehoerigkeit. Welche Teile es sind, holt Foyer
-- bei Bedarf von TMDB: die Liste aendert sich, wenn ein neuer Teil angekuendigt
-- wird, und eine Kopie davon waere schon morgen veraltet.

ALTER TABLE media_item
    ADD COLUMN collection_id   INT UNSIGNED NULL
        COMMENT 'TMDB-Kennung der Reihe',
    ADD COLUMN collection_name VARCHAR(255) NULL
        COMMENT 'Name der Reihe, fuer die Anzeige',
    ADD INDEX ix_item_collection (collection_id);
