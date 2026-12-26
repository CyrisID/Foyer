-- Die Besetzung eines Titels.
--
-- Sie kommt im selben TMDB-Abruf mit, in dem Foyer ohnehin external_ids und
-- release_dates mitholt — ein zusaetzlicher Aufruf ist nicht noetig. Abgelegt
-- als JSON neben genres, images und ratings, aus demselben Grund: es ist eine
-- kurze, geschlossene Liste, die nur zu diesem Titel gehoert und nach der
-- niemand sucht. Eine eigene Tabelle mit Fremdschluessel waere Aufwand ohne
-- Gegenwert.
--
-- Wiederholbar: IF NOT EXISTS.

ALTER TABLE media_item
    ADD COLUMN IF NOT EXISTS people LONGTEXT NULL AFTER ratings;
