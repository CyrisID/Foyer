-- Formate und ihre Punkte gab es im Grundschema schon, samt der Spalte
-- min_format_score am Profil. Was fehlte, war der Code, der sie liest.
--
-- Diese Migration legt deshalb keine Struktur an, sondern nur den Index, der
-- beim Bewerten gebraucht wird: die Punkte werden je Profil gelesen, und ohne
-- Index liest die Datenbank dafuer die ganze Tabelle.

ALTER TABLE profile_format_score
    ADD INDEX ix_pfs_profil (profile_id);
