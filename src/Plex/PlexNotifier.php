<?php

declare(strict_types=1);

namespace App\Plex;

use App\Core\Config;
use App\Core\HttpClientInterface;
use App\Core\Logger;

/**
 * Sagt Plex Bescheid, dass sich etwas geaendert hat.
 *
 * Ohne diesen Anstoss merkt Plex erst beim naechsten eigenen Durchlauf, dass
 * eine neue Folge da ist. Ein Fehlschlag darf den Import nie gefaehrden: die
 * Datei liegt dann trotzdem richtig, sie taucht in Plex nur spaeter auf.
 */
final class PlexNotifier
{
    public function __construct(
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly HttpClientInterface $http,
    ) {
    }

    /** @param list<string> $pfade */
    public function bibliothekAktualisiert(array $pfade): void
    {
        if ($pfade === []) {
            return;
        }

        $einstellungen = PlexSettings::aus($this->config);

        if (!$einstellungen->aktiv || !$einstellungen->bibliothekAktualisieren) {
            return;
        }

        if (!$einstellungen->serverErreichbar()) {
            $this->logger->debug('Plex ist eingeschaltet, aber Server oder Merkmal fehlen.');

            return;
        }

        try {
            $angestossen = (new PlexServerClient($this->http, $einstellungen, $this->logger))
                ->auffrischen($pfade);

            if ($angestossen > 0) {
                $this->logger->info(sprintf(
                    'Plex gebeten, %d %s neu einzulesen.',
                    $angestossen,
                    $angestossen === 1 ? 'Bibliothek' : 'Bibliotheken'
                ));
            }
        } catch (\Throwable $fehler) {
            $this->logger->warn('Plex war nicht erreichbar: ' . $fehler->getMessage());
        }
    }
}
