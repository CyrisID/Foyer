<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Core\Config;
use App\Core\HttpClientInterface;
use App\Domain\MediaType;

/**
 * Liefert die eingestellte Metadatenquelle.
 *
 * Filme und Serien lassen sich getrennt einstellen, weil die Quellen
 * unterschiedliche Staerken haben: OMDb kommt ohne Umschweife an Filme, TMDB
 * hat die besseren Folgenlisten und deutsche Beschreibungen.
 */
final class MetadataFactory
{
    /** @var array<string, class-string<MetadataProvider>> */
    public const QUELLEN = [
        'omdb' => OmdbClient::class,
        'tmdb' => TmdbClient::class,
        'plex' => PlexClient::class,
    ];

    public function __construct(
        private readonly Config $config,
        private readonly HttpClientInterface $http,
    ) {
    }

    public function fuer(MediaType $art): MetadataProvider
    {
        return $this->nach($this->schluesselFuer($art));
    }

    public function schluesselFuer(MediaType $art): string
    {
        $name = $art === MediaType::Movie ? 'metadata_provider_movie' : 'metadata_provider_series';
        $wert = (string) $this->config->setting($name, 'omdb');

        return isset(self::QUELLEN[$wert]) ? $wert : 'omdb';
    }

    /**
     * Die zweite Quelle, wenn die erste nichts findet.
     *
     * Gedacht fuer den Fall, der in der Praxis staendig vorkommt: Plex kennt,
     * was in der eigenen Bibliothek steht, und sonst nichts. Ein Titel, den man
     * gerade erst entdeckt hat, ist dort naturgemaess nicht zu finden — TMDB
     * kennt ihn. Der Rueckfall greift ausschliesslich dann, wenn die erste
     * Quelle keinen sicheren Treffer hatte; sie bleibt die massgebliche.
     *
     * Leer heisst «keiner». Dieselbe Quelle wie die erste waere sinnlos und
     * wird deshalb verworfen.
     */
    public function rueckfallFuer(MediaType $art): ?string
    {
        $name = $art === MediaType::Movie ? 'metadata_fallback_movie' : 'metadata_fallback_series';
        $wert = (string) $this->config->setting($name, '');

        if ($wert === '' || !isset(self::QUELLEN[$wert]) || $wert === $this->schluesselFuer($art)) {
            return null;
        }

        return $this->eingerichtet($wert) ? $wert : null;
    }

    /**
     * Erste Quelle, dann Rueckfall — in dieser Reihenfolge.
     *
     * @return list<string>
     */
    public function ketteFuer(MediaType $art): array
    {
        $kette = [$this->schluesselFuer($art)];
        $zweite = $this->rueckfallFuer($art);

        if ($zweite !== null) {
            $kette[] = $zweite;
        }

        return $kette;
    }

    /**
     * Baut die Quelle.
     *
     * Mit $vorlaeufig lassen sich einzelne Einstellungen ueberschreiben, ohne
     * sie zu speichern. Gebraucht wird das beim Pruefknopf: ein neu
     * eingetippter Schluessel soll sich pruefen lassen, bevor er gespeichert
     * wird, und eine Pruefung darf nichts hinterlassen.
     *
     * Diese Methode ist die einzige Stelle, an der Quellen entstehen. Eine
     * zweite gab es schon einmal, im Einstellungscontroller, und sie hat
     * prompt Plex nicht mitbekommen: der Pruefknopf landete dann bei OMDb und
     * meldete einen fehlenden OMDb-Schluessel.
     *
     * @param array<string, string> $vorlaeufig
     */
    public function nach(string $schluessel, array $vorlaeufig = []): MetadataProvider
    {
        $wert = fn (string $name, string $vorgabe = ''): string => trim($vorlaeufig[$name] ?? '') !== ''
            ? trim($vorlaeufig[$name])
            : (string) $this->config->setting($name, $vorgabe);

        return match ($schluessel) {
            'plex' => new PlexClient($this->http, \App\Plex\PlexSettings::aus($this->config)),
            'tmdb' => new TmdbClient(
                $this->http,
                $wert('tmdb_api_key'),
                $wert('metadata_language', 'de-DE')
            ),
            default => new OmdbClient($this->http, $wert('omdb_api_key')),
        };
    }

    /** Ist die gewaehlte Quelle ueberhaupt einsatzbereit? */
    public function eingerichtet(string $schluessel): bool
    {
        return match ($schluessel) {
            // Plex braucht keinen eigenen Schluessel, aber eine eingerichtete
            // und eingeschaltete Verbindung. Dieselbe Bedingung prueft auch
            // PlexClient::test(); waeren sie verschieden, gaelte die Quelle als
            // bereit und schluege trotzdem fehl.
            'plex'  => \App\Plex\PlexSettings::aus($this->config)->aktiv
                       && \App\Plex\PlexSettings::aus($this->config)->serverErreichbar(),
            'tmdb'  => trim((string) $this->config->setting('tmdb_api_key', '')) !== '',
            default => trim((string) $this->config->setting('omdb_api_key', '')) !== '',
        };
    }

    /** Was zu tun ist, damit die Quelle einsatzbereit wird. */
    public function wasFehlt(string $schluessel): string
    {
        return match ($schluessel) {
            'plex'  => 'Richte zuerst unter Einstellungen, Plex die Anbindung ein und schalte sie an.',
            'tmdb'  => 'Es ist kein TMDB-Schlüssel hinterlegt.',
            default => 'Es ist kein OMDb-Schlüssel hinterlegt.',
        };
    }

    /**
     * Alle Quellen mit ihren Eigenheiten, fuer die Auswahl in der Oberflaeche.
     *
     * @return array<string, array{name:string, schluesselnoetig:bool, hinweis:string}>
     */
    public static function uebersicht(): array
    {
        return [
            'omdb' => [
                'name'             => 'OMDb',
                'schluesselnoetig' => true,
                'hinweis'          => 'Kostenloser Schlüssel, 1.000 Abfragen am Tag. '
                    . 'Beschreibungen nur auf Englisch, zu einzelnen Folgen kein Text.',
            ],
            'tmdb' => [
                'name'             => 'TMDB',
                'schluesselnoetig' => true,
                'hinweis'          => 'Kostenlos für private Nutzung, deutsche Beschreibungen, '
                    . 'vollständige Folgenlisten. Für gewerbliche Nutzung kostenpflichtig.',
            ],
            'plex' => [
                'name'             => 'Plex',
                'schluesselnoetig' => false,
                'hinweis'          => 'Kein weiteres Konto und kein Kontingent: Foyer fragt deinen '
                    . 'Plex-Server, der die Metadaten längst geholt hat. Beide zeigen dann dasselbe. '
                    . 'Setzt eine eingerichtete Plex-Anbindung voraus.',
            ],
        ];
    }
}
