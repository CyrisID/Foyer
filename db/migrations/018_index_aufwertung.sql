-- Ein Index auf das Aufwertungsmerkmal.
--
-- Der Normalfall nach einiger Zeit: die meisten Einheiten sind abgewaehlt —
-- alte Serien, die es in der Wunschqualitaet nie geben wird. Ohne Index liest
-- die Aufwertungssuche dafuer jedes Mal den ganzen Bestand durch, obwohl nur
-- eine Handvoll Zeilen ueberhaupt in Frage kommt.
--
-- Zusammen mit monitored, weil beide Bedingungen immer gemeinsam auftreten.

ALTER TABLE media_unit
    ADD INDEX ix_unit_upgrade (upgrade_wanted, monitored);
