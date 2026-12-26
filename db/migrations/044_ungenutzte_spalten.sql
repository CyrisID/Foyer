-- Zehn Spalten aus dem Grundschema, die kein Code liest oder schreibt.
--
-- Gefunden bei der Durchsicht in 0.8.30: in keiner Zeile von src, bin,
-- public, templates oder tests genannt, und in der produktiven Datenbank
-- standen nur Vorgabewerte darin. Sie kosten nichts Messbares, tragen aber
-- Begriffe, die Foyer nie umgesetzt hat (Verfuegbarkeitsstufen,
-- Szenenzaehlung, Formatpunkte am Ziel, geschaetztes Ende).
--
-- Wiederholbar: DROP COLUMN IF EXISTS.

ALTER TABLE media_item
    DROP COLUMN IF EXISTS search_on_add,
    DROP COLUMN IF EXISTS minimum_availability;

ALTER TABLE media_unit
    DROP COLUMN IF EXISTS scene_season,
    DROP COLUMN IF EXISTS scene_number,
    DROP COLUMN IF EXISTS unverified_scene_numbering;

ALTER TABLE media_file          DROP COLUMN IF EXISTS format_score;
ALTER TABLE quality_profile     DROP COLUMN IF EXISTS cutoff_format_score;
ALTER TABLE custom_format       DROP COLUMN IF EXISTS include_when_renaming;
ALTER TABLE quality_definition  DROP COLUMN IF EXISTS applies_to;
ALTER TABLE queue_item          DROP COLUMN IF EXISTS estimated_completion;
