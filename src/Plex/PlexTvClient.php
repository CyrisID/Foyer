<?php

declare(strict_types=1);

namespace App\Plex;

use App\Core\HttpClientInterface;

/**
 * Zugriff auf plex.tv.
 *
 * Die Anmeldung laeuft ueber das PIN-Verfahren: Foyer fordert eine
 * vierstellige Kennung an, schickt den Benutzer damit zu Plex, und fragt
 * anschliessend nach, ob er sie eingeloest hat. Der Vorteil gegenueber einer
 * Kennwortabfrage ist, dass Foyer das Plex-Kennwort nie zu sehen bekommt.
 *
 * Alle Anfragen brauchen eine Geraetekennung. Sie muss ueber die Zeit gleich
 * bleiben, sonst erscheint Foyer bei Plex nach jedem Aufruf als neues Geraet.
 */
final class PlexTvClient
{
    private const BASIS     = 'https://plex.tv';
    private const METADATEN = 'https://metadata.provider.plex.tv';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $clientId,
        private readonly string $produkt = 'Foyer',
        private readonly string $version = '1.0',
    ) {
    }

    /**
     * Fordert eine Anmeldekennung an.
     *
     * @return array{id:int, code:string}
     */
    public function pinAnfordern(): array
    {
        $antwort = $this->http->postForm(
            self::BASIS . '/api/v2/pins',
            ['strong' => 'true'],
            [],
            $this->kopfzeilen()
        );

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("plex.tv antwortete mit HTTP {$antwort->status}.");
        }

        $daten = $antwort->json();

        if (!isset($daten['id'], $daten['code'])) {
            throw new \RuntimeException('plex.tv hat keine Anmeldekennung geliefert.');
        }

        return ['id' => (int) $daten['id'], 'code' => (string) $daten['code']];
    }

    /** Die Adresse, an die der Benutzer geschickt wird. */
    public function anmeldeAdresse(string $code, string $rueckkehr): string
    {
        return 'https://app.plex.tv/auth#?' . http_build_query([
            'clientID'                     => $this->clientId,
            'code'                         => $code,
            'forwardUrl'                   => $rueckkehr,
            'context[device][product]'     => $this->produkt,
            'context[device][deviceName]'  => $this->produkt,
        ]);
    }

    /** Liefert das Merkmal, sobald der Benutzer die Kennung eingeloest hat. */
    public function pinEinloesen(int $pinId): ?string
    {
        $antwort = $this->http->get(self::BASIS . "/api/v2/pins/$pinId", [], $this->kopfzeilen());

        if (!$antwort->isSuccess()) {
            return null;
        }

        $merkmal = $antwort->json()['authToken'] ?? null;

        return is_string($merkmal) && $merkmal !== '' ? $merkmal : null;
    }

    /**
     * Das Konto hinter einem Merkmal.
     *
     * @return array{id:int, username:string, email:?string, thumb:?string}
     */
    public function konto(string $merkmal): array
    {
        $antwort = $this->http->get(
            self::BASIS . '/api/v2/user',
            [],
            [...$this->kopfzeilen(), "X-Plex-Token: $merkmal"]
        );

        if ($antwort->status === 401) {
            throw new \RuntimeException('Plex hat das Merkmal abgelehnt.');
        }

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("plex.tv antwortete mit HTTP {$antwort->status}.");
        }

        $daten = $antwort->json();

        return [
            'id'       => (int) ($daten['id'] ?? 0),
            'username' => (string) ($daten['username'] ?? $daten['title'] ?? ''),
            'email'    => isset($daten['email']) ? (string) $daten['email'] : null,
            'thumb'    => isset($daten['thumb']) ? (string) $daten['thumb'] : null,
        ];
    }

    /**
     * Die Konten, denen der Besitzer seinen Server freigegeben hat.
     *
     * Dieser Endpunkt liefert XML, nicht JSON. Er ist alt, aber der einzige,
     * der Freunde und Konten des Haushalts zusammen ausgibt.
     *
     * @return list<array{id:int, username:string, email:?string, server:bool}>
     */
    public function freigegebeneKonten(string $besitzerMerkmal, string $machineId): array
    {
        $antwort = $this->http->get(
            self::BASIS . '/api/users',
            [],
            [...$this->kopfzeilen(), "X-Plex-Token: $besitzerMerkmal"]
        );

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("plex.tv antwortete mit HTTP {$antwort->status}.");
        }

        $konten = [];

        foreach ($antwort->xml()->User ?? [] as $konto) {
            $hatZugang = false;

            foreach ($konto->Server ?? [] as $server) {
                if ($machineId === '' || (string) $server['machineIdentifier'] === $machineId) {
                    $hatZugang = true;
                    break;
                }
            }

            $konten[] = [
                'id'       => (int) $konto['id'],
                'username' => (string) ($konto['username'] ?: $konto['title']),
                'email'    => ((string) $konto['email']) ?: null,
                'server'   => $hatZugang,
            ];
        }

        return $konten;
    }

    /**
     * Darf dieses Konto auf den eigenen Server?
     *
     * Wer nicht der Besitzer ist, braucht eine Freigabe fuer genau diesen
     * Server. Der Besitzer steht nicht in seiner eigenen Freigabeliste; er ist
     * das Konto hinter dem Merkmal des Servers. Seit 0.8.20 fragt die
     * Anmeldung jedes Mal, nicht nur beim ersten Mal, und ohne diese Ausnahme
     * kaeme der Besitzer selbst nicht mehr hinein.
     */
    public function hatZugang(string $besitzerMerkmal, string $machineId, int $kontoId): bool
    {
        foreach ($this->freigegebeneKonten($besitzerMerkmal, $machineId) as $konto) {
            if ($konto['id'] === $kontoId) {
                return $konto['server'];
            }
        }

        return $this->konto($besitzerMerkmal)['id'] === $kontoId;
    }

    /**
     * Die Merkliste eines Kontos.
     *
     * Plex liefert je Eintrag mehrere Kennungen mit, darunter die von TMDB.
     * Genau die braucht Foyer, deshalb wird includeGuids mitgeschickt.
     *
     * @return list<array{titel:string, jahr:?int, art:string, tmdb:?int, poster:?string}>
     */
    public function merkliste(string $merkmal, int $anzahl = 100): array
    {
        $antwort = $this->http->get(
            self::METADATEN . '/library/sections/watchlist/all',
            ['includeGuids' => 1, 'X-Plex-Container-Start' => 0, 'X-Plex-Container-Size' => $anzahl],
            [...$this->kopfzeilen(), "X-Plex-Token: $merkmal"]
        );

        if (!$antwort->isSuccess()) {
            throw new \RuntimeException("Die Merkliste war nicht abrufbar (HTTP {$antwort->status}).");
        }

        $eintraege = $antwort->json()['MediaContainer']['Metadata'] ?? [];
        $liste     = [];

        foreach ($eintraege as $eintrag) {
            $tmdb = null;

            foreach ($eintrag['Guid'] ?? [] as $kennung) {
                if (preg_match('#^tmdb://(\d+)$#', (string) ($kennung['id'] ?? ''), $treffer) === 1) {
                    $tmdb = (int) $treffer[1];
                    break;
                }
            }

            $liste[] = [
                'titel'  => (string) ($eintrag['title'] ?? ''),
                'jahr'   => isset($eintrag['year']) ? (int) $eintrag['year'] : null,
                'art'    => ($eintrag['type'] ?? '') === 'show' ? 'series' : 'movie',
                'tmdb'   => $tmdb,
                'poster' => isset($eintrag['thumb']) ? (string) $eintrag['thumb'] : null,
            ];
        }

        return $liste;
    }

    /** @return list<string> */
    private function kopfzeilen(): array
    {
        return [
            'Accept: application/json',
            'X-Plex-Client-Identifier: ' . $this->clientId,
            'X-Plex-Product: ' . $this->produkt,
            'X-Plex-Version: ' . $this->version,
            'X-Plex-Device: ' . $this->produkt,
            'X-Plex-Device-Name: ' . $this->produkt,
            'X-Plex-Platform: Windows',
        ];
    }
}
