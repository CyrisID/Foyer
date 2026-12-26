-- Die IMDb-Kennung eines Antrags.
--
-- «Entdecken» sucht beim Indexer, und was dort aufgenommen wird, heisst wie
-- der Releasename: «Selbst ist der Koch - The Recipe», «Ploetzlich
-- Professor». Das sind keine Katalogtitel, und der Metadatenabgleich fand dazu
-- nichts: kein Poster, keine Beschreibung. Viele Indexer nennen zum Release
-- aber die IMDb-Kennung. Sie wird jetzt mit dem Antrag gespeichert und an den
-- Eintrag weitergegeben; TMDB- und TVDB-Nummer hatten schon eine Spalte.
ALTER TABLE request ADD COLUMN imdb_id VARCHAR(16) NULL AFTER tvdb_id;
