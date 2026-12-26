-- Persönliche Einstellungen je Benutzer: Farbschema, Begrüßungsband,
-- bevorzugte Bestandsansicht. Bewusst als JSON, weil hier über die Zeit
-- Kleinigkeiten dazukommen, die keine eigene Spalte rechtfertigen.

ALTER TABLE app_user
    ADD COLUMN IF NOT EXISTS preferences JSON NULL COMMENT 'Darstellung und persönliche Vorgaben';
