-- Gilt «MULTi» als Treffer fuer die geforderte Sprache?
--
-- Bisher ja, und in aller Regel stimmt das auch: ein Multi-Release enthaelt
-- meistens die gesuchte Sprache. Wenn nicht, liegen sechzig Gigabyte im Regal,
-- die niemand anschauen kann — und das faellt erst beim Abspielen auf.
--
-- Wer das nicht will, schaltet es hier ab: dann zaehlt nur eine ausdrueckliche
-- Sprachangabe. Das kostet Treffer, spart aber vergebliche Downloads.
--
-- Vorgabe bleibt das bisherige Verhalten.

ALTER TABLE quality_profile
    ADD COLUMN multi_gilt TINYINT(1) NOT NULL DEFAULT 1
        COMMENT 'Zaehlt «MULTi» als Treffer fuer die geforderte Sprache?';
