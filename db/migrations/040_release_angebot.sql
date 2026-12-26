-- Was eine Handsuche angeboten hat, auf dem Server aufgehoben.
--
-- Die Adresse, unter der ein Release abzuholen ist, traegt den Schluessel des
-- Indexers. Bis 0.8.18 ging sie mit jedem Treffer an den Browser und kam beim
-- Holen von dort zurueck: «Entdecken» zeigte damit jedem Angemeldeten, auch
-- einem Antragsteller oder einem Plex-Freund, die Schluessel aller Indexer im
-- Quelltext der Seite, und ein Verwalter konnte Foyer eine beliebige Adresse
-- abrufen lassen.
--
-- Jetzt bleibt die Adresse hier. Der Browser bekommt nur die Kennung, und
-- geholt wird, was unter ihr abgelegt ist (siehe App\Indexer\Angebote).
-- Eintraege gelten einen Tag; aufgeraeumt wird bei jeder neuen Suche.
CREATE TABLE IF NOT EXISTS release_angebot (
    kennung    CHAR(32)      NOT NULL PRIMARY KEY COMMENT 'Zufallswert, der statt der Adresse an den Browser geht',
    indexer_id INT UNSIGNED  NOT NULL DEFAULT 0,
    titel      VARCHAR(512)  NOT NULL,
    download   TEXT          NOT NULL COMMENT 'Adresse der NZB, samt Schluessel des Indexers',
    guid       TEXT          NULL,
    angelegt   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_release_angebot_alter (angelegt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
