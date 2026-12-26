<?php

declare(strict_types=1);

namespace App\Plex;

use App\Core\Config;

/**
 * Die Plex-Einstellungen an einer Stelle gebuendelt. Sie liegen als
 * Schluessel-Wert-Paare in der Tabelle config, was fuer die Bedienung
 * praktisch ist, im Code aber unuebersichtlich waere.
 */
final class PlexSettings
{
    public function __construct(
        public readonly bool $aktiv,
        public readonly string $host,
        public readonly int $port,
        public readonly bool $ssl,
        public readonly string $urlBase,
        public readonly string $token,
        public readonly string $machineId,
        public readonly bool $bibliothekAktualisieren,
        public readonly bool $anmeldung,
        public readonly bool $watchlist,
        public readonly string $mapFrom,
        public readonly string $mapTo,
        public readonly string $clientId,
    ) {
    }

    public static function aus(Config $config): self
    {
        return new self(
            aktiv:                   $config->settingBool('plex_enabled'),
            host:                    (string) $config->setting('plex_host', ''),
            port:                    $config->settingInt('plex_port', 32400),
            ssl:                     $config->settingBool('plex_ssl'),
            urlBase:                 (string) $config->setting('plex_url_base', ''),
            token:                   (string) $config->setting('plex_token', ''),
            machineId:               (string) $config->setting('plex_machine_id', ''),
            bibliothekAktualisieren: $config->settingBool('plex_update_library', true),
            anmeldung:               $config->settingBool('plex_login_enabled'),
            watchlist:               $config->settingBool('plex_watchlist'),
            mapFrom:                 (string) $config->setting('plex_map_from', ''),
            mapTo:                   (string) $config->setting('plex_map_to', ''),
            clientId:                (string) $config->setting('plex_client_id', ''),
        );
    }

    public function serverErreichbar(): bool
    {
        return $this->host !== '' && $this->token !== '';
    }

    public function url(string $pfad = ''): string
    {
        $schema = $this->ssl ? 'https' : 'http';
        $basis  = trim($this->urlBase, '/');
        $unter  = $basis === '' ? '' : "/$basis";

        return sprintf('%s://%s:%d%s/%s', $schema, $this->host, $this->port, $unter, ltrim($pfad, '/'));
    }

    /**
     * Uebersetzt einen Pfad aus Sicht von Foyer in die Sicht von Plex.
     *
     * Beide sehen dieselbe Bibliothek oft unter verschiedenen Pfaden, etwa
     * wenn Plex in einem Container laeuft oder auf einer Netzfreigabe. Ohne
     * diese Uebersetzung findet Plex den Ordner nicht, den es auffrischen soll.
     */
    public function uebersetze(string $pfad): string
    {
        if ($this->mapFrom === '') {
            return $pfad;
        }

        $von = rtrim(str_replace('\\', '/', $this->mapFrom), '/');
        $auf = rtrim(str_replace('\\', '/', $this->mapTo), '/');
        $ist = str_replace('\\', '/', $pfad);

        return str_starts_with(strtolower($ist), strtolower($von))
            ? $auf . substr($ist, strlen($von))
            : $pfad;
    }
}
