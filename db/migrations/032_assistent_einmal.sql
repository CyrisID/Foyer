-- Der Assistent gehoert zur Installation: einmal danach, dann nie wieder.
--
-- Er ist aus dem Menue verschwunden und schliesst sich, sobald seine letzte
-- Seite erreicht ist. Wo schon alles eingerichtet ist, Indexer, Download-Client
-- und Bibliotheksordner, gilt das als erreicht: dort ist er ab sofort zu.
INSERT INTO config (name, value)
SELECT 'einrichtung_abgeschlossen', '1' FROM DUAL
 WHERE EXISTS (SELECT 1 FROM indexer)
   AND EXISTS (SELECT 1 FROM download_client)
   AND EXISTS (SELECT 1 FROM root_folder)
ON DUPLICATE KEY UPDATE value = '1';
