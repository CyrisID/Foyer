<?php

declare(strict_types=1);

namespace App\Indexer;

/**
 * Fertig eingerichtete Indexer zum Auswaehlen.
 *
 * Der Zweck ist bescheiden, aber nuetzlich: eine Grundadresse abzutippen ist
 * fehleranfaellig, und ein Tippfehler darin sieht am Ende genauso aus wie ein
 * falscher Schluessel. Wer seinen Indexer in der Liste findet, traegt nur noch
 * den Schluessel ein.
 *
 * Jede Adresse hier wurde gegen ?t=caps geprueft, das ohne Zugangsdaten
 * antwortet. Aufgenommen ist nur, was mit einem caps-Dokument geantwortet und
 * dabei die Kategorien 2000 (Filme) und 5000 (Serien) gemeldet hat; ohne die
 * beiden waere ein Indexer fuer Foyer nutzlos.
 *
 * Die Liste ist eine Starthilfe und kein Verzeichnis. Sie kann veralten, und
 * eigene Adressen bleiben jederzeit von Hand eintragbar.
 */
final class BekannteIndexer
{
    /**
     * @return array<string, array{name:string, url:string, hinweis:string}>
     */
    public static function alle(): array
    {
        return [
            'nzbfinder' => [
                'name'    => 'NZBFinder',
                'url'     => 'https://nzbfinder.ws',
                'hinweis' => 'Kennt neben der TVDB- auch die TMDB-Kennung, sucht also genauer.',
            ],
            'nzbgeek' => [
                'name'    => 'NZBgeek',
                'url'     => 'https://api.nzbgeek.info',
                'hinweis' => '',
            ],
            'drunkenslug' => [
                'name'    => 'DrunkenSlug',
                'url'     => 'https://drunkenslug.com',
                'hinweis' => '',
            ],
            'nzbplanet' => [
                'name'    => 'NZBPlanet',
                'url'     => 'https://api.nzbplanet.net',
                'hinweis' => '',
            ],
            'dognzb' => [
                'name'    => 'DOGnzb',
                'url'     => 'https://api.dognzb.cr',
                'hinweis' => '',
            ],
            'abnzb' => [
                'name'    => 'abNZB',
                'url'     => 'https://abnzb.com',
                'hinweis' => '',
            ],
            'nzbsu' => [
                'name'    => 'NZB.su',
                'url'     => 'https://api.nzb.su',
                'hinweis' => '',
            ],
            'althub' => [
                'name'    => 'altHUB',
                'url'     => 'https://althub.co.za',
                'hinweis' => '',
            ],
            'tabularasa' => [
                'name'    => 'Tabula Rasa',
                'url'     => 'https://tabula-rasa.pw',
                'hinweis' => 'Kennt neben der TVDB- auch die TMDB-Kennung.',
            ],
            'miatrix' => [
                'name'    => 'Miatrix',
                'url'     => 'https://miatrix.com',
                'hinweis' => '',
            ],
        ];
    }
}
