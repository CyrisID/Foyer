-- Repariert Installationen, die 004 in seiner ersten Fassung ausgeführt haben.
--
-- Dort standen Wegnehmen und Anlegen desselben Indexnamens in einer
-- gemeinsamen Anweisung, wodurch beide Indizes auf media_unit ersatzlos
-- verschwanden. Wer 004 in der berichtigten Fassung ausgeführt hat, für den
-- ändert diese Migration nichts.

ALTER TABLE media_unit ADD INDEX IF NOT EXISTS ix_unit_air (air_date);
ALTER TABLE media_unit ADD INDEX IF NOT EXISTS ix_unit_monitored (monitored, air_date);
ALTER TABLE media_item ADD INDEX IF NOT EXISTS ix_item_sort (sort_title);
