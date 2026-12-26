-- Die Metadatenquelle wird austauschbar.
--
-- Bisher war TMDB fest verdrahtet: media_item.tmdb_id war zugleich Kennung und
-- Herkunft. Jetzt steht in metadata_source, welche Quelle die Angaben geliefert
-- hat, und in metadata_id ihre Kennung. Als Zeichenkette, weil nicht jede
-- Quelle nummeriert: OMDb benutzt die IMDb-Kennung wie tt0111161.
--
-- tmdb_id, tvdb_id und imdb_id bleiben als Querverweise erhalten; der Indexer
-- sucht damit gezielter, und beim Wechsel der Quelle geht nichts verloren.

ALTER TABLE media_item
    ADD COLUMN IF NOT EXISTS metadata_source VARCHAR(16) NULL COMMENT 'tmdb, omdb',
    ADD COLUMN IF NOT EXISTS metadata_id     VARCHAR(32) NULL COMMENT 'Kennung bei der Quelle';

ALTER TABLE media_item ADD INDEX IF NOT EXISTS ix_item_metadata (metadata_source, metadata_id);

ALTER TABLE request
    ADD COLUMN IF NOT EXISTS metadata_source VARCHAR(16) NULL,
    ADD COLUMN IF NOT EXISTS metadata_id     VARCHAR(32) NULL;

-- Was bisher da ist, stammt aus TMDB.
UPDATE media_item SET metadata_source = 'tmdb', metadata_id = tmdb_id
 WHERE tmdb_id IS NOT NULL AND metadata_source IS NULL;

UPDATE request SET metadata_source = 'tmdb', metadata_id = tmdb_id
 WHERE tmdb_id IS NOT NULL AND metadata_source IS NULL;

INSERT IGNORE INTO config (name, value) VALUES
    ('metadata_provider_movie',  'omdb'),
    ('metadata_provider_series', 'omdb'),
    ('omdb_api_key',             '');
