# Datenbank

`migrations/` enthält alle Schemaänderungen, fortlaufend nummeriert. Die
Erstinstallation ist keine Sonderform: sie führt schlicht alle Migrationen ab
Stand 0 aus. Ein Update führt die aus, die noch fehlen.

Regeln:

- Eine Datei wird nach dem Ausrollen nie mehr geändert. Korrekturen kommen als
  neue Migration.
- Der Dateiname beginnt mit drei Ziffern, danach ein sprechender Name.
- Der erreichte Stand steht in `config.schema_version` und wird vom Migrator
  gesetzt, nicht von der Migration selbst.
