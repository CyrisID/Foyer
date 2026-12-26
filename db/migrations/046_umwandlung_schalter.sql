-- Dolby Vision 5 umwandeln nur noch auf Wunsch (0.8.34).
--
-- Ob der Fernseher Dolby Vision kann, weiss Foyer nicht. Ab Werk bleibt die
-- Umwandlung deshalb aus und wird unter Einstellungen, Allgemein eingeschaltet.
-- Wo seit 0.8.31 schon umgewandelt wird, also Auftraege bestehen, bleibt sie
-- eingeschaltet.

INSERT IGNORE INTO config (name, value)
SELECT 'umwandlung_aktiv', '1' FROM DUAL WHERE EXISTS (SELECT 1 FROM umwandlung);
