<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;
use App\Indexer\ReleaseInfo;

/**
 * Was SABnzbd und NZBGet gleich machen: die NZB holen, das Kennwort finden,
 * die Adresse der Schnittstelle bauen.
 *
 * Bis 0.8.29 stand das in beiden Clients wortgleich. Verschieden ist, wie das
 * Release beim Client ankommt: SABnzbd nimmt ein Formular mit Datei und
 * eigenem Kennwortfeld, NZBGet einen JSON-RPC-Aufruf mit
 * Nachbearbeitungsparametern.
 */
abstract class AbstractDownloadClient implements DownloadClientInterface
{
    /** Aus der Kennwortliste, falls die drei Quellen nichts hergaben. */
    private ?string $ausListe = null;

    /** @var array{kennwort: string, quelle: string}|null Was zuletzt mitging. */
    private ?array $benutzt = null;

    /** @param array<string, mixed> $settings */
    public function __construct(
        protected readonly HttpClientInterface $http,
        protected readonly array $settings,
    ) {
    }

    public function letztesKennwort(): ?array
    {
        return $this->benutzt;
    }

    public function mitKennwort(?string $kennwort): static
    {
        $this->ausListe = $kennwort;

        return $this;
    }

    /**
     * Holt die NZB beim Indexer und sucht ihr Kennwort.
     *
     * Eine Absage des Indexers faellt schon hier auf, bevor etwas an den
     * Client geht (NzbAbruf). Das Kennwort kommt aus der NZB, dem Namen oder
     * der Antwort, ersatzweise aus der Kennwortliste.
     *
     * @return array{0: HttpResponse, 1: string|null} NZB und Kennwort
     */
    protected function nzbMitKennwort(ReleaseInfo $release): array
    {
        $nzb = $this->http->get($release->downloadUrl);

        NzbAbruf::pruefe($nzb);

        $gefunden = Kennwort::findeMitQuelle($nzb->body, $release->title, [], $nzb);

        if ($gefunden === null && $this->ausListe !== null) {
            $gefunden = ['kennwort' => $this->ausListe, 'quelle' => 'liste'];
        }

        $this->benutzt = $gefunden;

        return [$nzb, $gefunden['kennwort'] ?? null];
    }

    /**
     * Die Adresse der Schnittstelle.
     *
     * Fehlen Host oder Port (ein unvollstaendig gespeicherter Client), gibt es
     * eine Adresse, die sauber scheitert, statt einer Warnung «Undefined array
     * key» bei jedem Abgleich.
     */
    protected function adresse(string $pfad, int $vorgabePort): string
    {
        $base = trim((string) ($this->settings['url_base'] ?? ''), '/');

        return sprintf(
            '%s://%s:%d%s%s',
            ($this->settings['use_ssl'] ?? false) ? 'https' : 'http',
            (string) ($this->settings['host'] ?? 'localhost'),
            (int) ($this->settings['port'] ?? $vorgabePort),
            $base === '' ? '' : "/$base",
            $pfad
        );
    }
}
