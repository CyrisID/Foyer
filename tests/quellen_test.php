<?php

declare(strict_types=1);

/**
 * Prueft, dass die Metadatenquellen austauschbar sind.
 *
 * Der Kern ist nicht, dass OMDb funktioniert, sondern dass beide Quellen
 * dieselben Wertobjekte fuellen. Sonst waere die Austauschbarkeit nur auf dem
 * Papier vorhanden und der erste Wechsel wuerde Daten zerschiessen.
 *
 * Aufruf: php tests/quellen_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/doubles/FakeOmdbHttp.php';
require __DIR__ . '/doubles/FakeTmdbHttp.php';
require __DIR__ . '/doubles/FakePlexMetadata.php';

use App\Core\Config;
use App\Core\Database;
use App\Domain\MediaType;
use App\Metadata\MetadataFactory;
use App\Metadata\MetadataProvider;
use App\Metadata\OmdbClient;
use App\Metadata\PlexClient;
use App\Plex\PlexSettings;
use App\Metadata\TmdbClient;
use App\Testing\FakeOmdbHttp;
use App\Testing\FakePlexMetadata;
use App\Testing\FakeTmdbHttp;

$bestanden   = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-58s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-58s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

// --- 1  OMDb: Suche ---------------------------------------------------------

echo "\n== 1  OMDb: Suchen\n";

$omdb = new OmdbClient(new FakeOmdbHttp(), 'probe-schluessel');

$treffer = $omdb->search('exilant');
pruefe('Drei Treffer', count($treffer), 3);
pruefe('Die Kennung ist die von IMDb', $treffer[0]->providerId, 'tt3230854');
pruefe('Die Quelle steht dabei', $treffer[0]->quelle, 'omdb');
pruefe('Serie als Serie erkannt', $treffer[0]->mediaType, MediaType::Series);
pruefe('Jahresbereich auf das Startjahr gebracht', $treffer[0]->year, 2015);
pruefe('Ein fehlendes Poster wird zu null', $treffer[2]->posterPath, null);

pruefe('Nach Art gefiltert',
    count((new OmdbClient(new FakeOmdbHttp(), 'x'))->search('alles', null, MediaType::Movie)), 2);
pruefe('Ohne Treffer eine leere Liste',
    count((new OmdbClient(new FakeOmdbHttp(), 'x'))->search('gibtsnicht')), 0);

// --- 2  OMDb: Einzelheiten --------------------------------------------------

echo "\n== 2  OMDb: Einzelheiten\n";

$film = $omdb->movie('tt15239678');
pruefe('Titel', $film->title, 'Dorn: Part Two');
pruefe('Jahr', $film->year, 2024);
pruefe('Laufzeit aus «166 min»', $film->runtime, 166);
pruefe('Genres aufgeteilt', count($film->genres), 3);
pruefe('Bewertung übernommen', $film->ratings['imdb']['value'] ?? null, 8.5);
pruefe('Stimmen ohne Tausendertrenner', $film->ratings['imdb']['votes'] ?? null, 561000);
pruefe('Sprache als Kürzel', $film->originalLanguage, 'en');
pruefe('Datum normalisiert', $film->releaseDate, '2024-03-01');
pruefe('IMDb-Kennung gesetzt', $film->imdbId, 'tt15239678');

$serie = $omdb->series('tt3230854');
pruefe('Beendete Serie am Jahresbereich erkannt', $serie->status, 'ended');

$laufend = $omdb->series('tt0944947');
pruefe('Laufende Serie ebenso', $laufend->status, 'continuing');
pruefe('«N/A» wird zu null, nicht zum Text', $laufend->overview, null);
pruefe('Laufzeit «N/A» wird zu 0', $laufend->runtime, 0);
pruefe('Freigabe «N/A» wird zu null', $laufend->certification, null);

// --- 3  OMDb: Staffeln ------------------------------------------------------

echo "\n== 3  OMDb: Staffeln\n";

$staffeln = $omdb->seasons('tt3230854');
pruefe('Zwei Staffeln', count($staffeln), 2);
pruefe('Drei Folgen je Staffel', count($staffeln[0]->episodes), 3);
pruefe('Folgennummer', $staffeln[0]->episodes[0]->number, 1);
pruefe('Sendedatum', $staffeln[0]->episodes[0]->airDate, '2015-01-01');
pruefe('Zur Folge gibt es keinen Text', $staffeln[0]->episodes[0]->overview, null);

// --- 4  OMDb: Fehlerfälle ---------------------------------------------------

echo "\n== 4  OMDb: wenn etwas klemmt\n";

try {
    (new OmdbClient(new FakeOmdbHttp(FakeOmdbHttp::FALSCHER_SCHLUESSEL), 'falsch'))->test();
    pruefe('Falscher Schlüssel fällt auf', 'kein Fehler', 'Fehler erwartet');
} catch (\RuntimeException $fehler) {
    pruefe('Falscher Schlüssel fällt auf',
        str_contains($fehler->getMessage(), 'lehnt den Schlüssel ab'), true);
}

try {
    (new OmdbClient(new FakeOmdbHttp(FakeOmdbHttp::KONTINGENT), 'x'))->test();
    pruefe('Erschöpftes Kontingent fällt auf', 'kein Fehler', 'Fehler erwartet');
} catch (\RuntimeException $fehler) {
    pruefe('Erschöpftes Kontingent fällt auf',
        str_contains($fehler->getMessage(), 'Request limit'), true);
}

try {
    (new OmdbClient(new FakeOmdbHttp(), ''))->search('x');
    pruefe('Fehlender Schlüssel fällt auf', 'kein Fehler', 'Fehler erwartet');
} catch (\RuntimeException $fehler) {
    pruefe('Fehlender Schlüssel fällt auf',
        str_contains($fehler->getMessage(), 'kein OMDb-Schlüssel'), true);
}

pruefe('Eine geglückte Prüfung nennt den Titel',
    str_contains((new OmdbClient(new FakeOmdbHttp(), 'x'))->test(), 'Harborview'), true);

// --- 4b  Plex als Quelle ----------------------------------------------------

echo "\n== 4b  Plex\n";

$plexEinstellungen = new PlexSettings(
    aktiv: true, host: '127.0.0.1', port: 32400, ssl: false, urlBase: '',
    token: 'plex-merkmal', machineId: 'abc', bibliothekAktualisieren: true,
    anmeldung: false, watchlist: false, mapFrom: '', mapTo: '', clientId: 'test'
);

$plex = new PlexClient(new FakePlexMetadata(), $plexEinstellungen);

// Plex legt Filme unter Video ab, Serien unter Metadata. Beide müssen ankommen.
$film = $plex->search('Dorn')[0] ?? null;
pruefe('Ein Film wird gefunden, obwohl er unter Video liegt', $film?->title, 'Dorn: Part Two');
pruefe('Die Kennung trägt die Herkunft', $film?->providerId, 's:101');
pruefe('Die Quelle ist Plex', $film?->quelle, 'plex');

$serie = $plex->search('Chronisten')[0] ?? null;
pruefe('Eine Serie wird gefunden', $serie?->mediaType, MediaType::Series);

// Die Fremdkennungen sind wertvoll: der Indexer sucht damit gezielter.
pruefe('TMDB-Kennung aus der Guid-Liste gezogen', $film?->tmdbId, 693134);
pruefe('IMDb-Kennung ebenso', $film?->imdbId, 'tt15239678');

$einzeln = $plex->movie('s:101');
pruefe('Laufzeit von Millisekunden auf Minuten', $einzeln->runtime, 166);
pruefe('Genres übernommen', count($einzeln->genres), 2);
pruefe('Freigabe übernommen', $einzeln->certification, 'FSK 12');
pruefe('Poster und Szenenbild', array_keys($einzeln->images), ['poster', 'backdrop']);
pruefe('Bewertungen beider Art', array_keys($einzeln->ratings), ['kritik', 'publikum']);

$show = $plex->series('s:201');
pruefe('Beendete Serie erkannt', $show->status, 'ended');

$staffeln = $plex->seasons('s:201');
pruefe('Zwei Staffeln', count($staffeln), 2);
pruefe('Specials sind Staffel 0', $staffeln[0]->number, 0);
pruefe('Drei Folgen', count($staffeln[1]->episodes), 3);
pruefe('Folge mit Beschreibung', $staffeln[1]->episodes[0]->overview, 'Beschreibung zu Folge 1.');
pruefe('Folgenlaufzeit in Minuten', $staffeln[1]->episodes[0]->runtime, 55);
pruefe('Sendedatum', $staffeln[1]->episodes[0]->airDate, '2019-05-01');

// Der Server wird zuerst gezielt in seinen Bibliotheken befragt. Kennt er den
// Filter nicht, muss die allgemeine Suche einspringen; welche Form ein Server
// spricht, laesst sich von aussen nicht ansehen.
$nurHubs = new PlexClient(new FakePlexMetadata(FakePlexMetadata::NUR_HUBS), $plexEinstellungen);
pruefe('Ohne Bibliotheksfilter springt die Hub-Suche ein',
    $nurHubs->search('Dorn')[0]?->title, 'Dorn: Part Two');
pruefe('Auch für Serien', $nurHubs->search('Chronisten')[0]?->mediaType, MediaType::Series);

// Was der eigene Server nicht hat, holt Discover. Die Antwort ist dabei
// verschachtelt, und der Name der Gruppe hat sich über die Zeit geändert —
// deshalb wird sie unabhängig von der Verschachtelung ausgewertet.
$fremd = $plex->search('Nur bei Discover');
pruefe('Discover springt ein, wenn der Server nichts hat', count($fremd) >= 1, true);
pruefe('Und markiert die Herkunft', $fremd[0]->providerId, 'd:90001');
pruefe('Die verschachtelte Antwort wird ausgewertet',
    $fremd[0]->title, 'Nur bei Discover');

// Die Verschachtelung von Discover ist nicht dokumentiert und hat sich über
// die Jahre geändert. Statt auf eine Schreibweise zu setzen, wird der ganze
// Baum durchsucht. Geprüft wird deshalb mit allen bekannten Formen — und einer
// erfundenen, die es so noch nicht gibt.
$formen = [
    'flach'          => ['MediaContainer' => ['Metadata' => ['EINTRAG']]],
    'als Video'      => ['MediaContainer' => ['Video' => ['EINTRAG']]],
    'in Huben'       => ['MediaContainer' => ['Hub' => [['Metadata' => ['EINTRAG']]]]],
    'SearchResult'   => ['MediaContainer' => ['SearchResult' => [['Metadata' => 'EINTRAG']]]],
    'SearchResults'  => ['MediaContainer' => ['SearchResults' => [['SearchResult' => [['Metadata' => 'EINTRAG']]]]]],
    'noch tiefer'    => ['A' => ['B' => ['C' => ['D' => ['EINTRAG']]]]],
];

$eintragVorlage = [
    'ratingKey' => '4711', 'type' => 'movie', 'title' => 'Egal wie verschachtelt', 'year' => 2020,
];

$sammler = new ReflectionMethod(PlexClient::class, 'sammleEintraege');
$blind   = new PlexClient(new FakePlexMetadata(), $plexEinstellungen);

$einsetzen = static function (array $form) use ($eintragVorlage) {
    array_walk_recursive($form, static function (&$wert) use ($eintragVorlage): void {
        if ($wert === 'EINTRAG') { $wert = $eintragVorlage; }
    });

    return $form;
};

foreach ($formen as $name => $form) {
    $gefunden = $sammler->invoke($blind, $einsetzen($form));
    pruefe("Antwortform «{$name}» wird ausgewertet", count($gefunden), 1);
}

pruefe('Was kein Eintrag ist, wird übergangen',
    count($sammler->invoke($blind, ['MediaContainer' => ['Directory' => [
        ['key' => '1', 'title' => 'Filme', 'type' => 'movie'],
    ]]])), 0);
pruefe('Und eine leere Antwort ergibt nichts',
    count($sammler->invoke($blind, ['MediaContainer' => []])), 0);

// Beim Beantragen zählt der Katalog, nicht der eigene Bestand: gesucht wird
// gerade nach dem, was fehlt. Ohne das fände man nur, was man schon hat.
$nurLokal  = $plex->search('Dorn');
$mitKatalog = $plex->search('Dorn', auchKatalog: true);
pruefe('Ohne Katalog nur der eigene Bestand', count($nurLokal), 1);
pruefe('Mit Katalog auch Fremdes', count($mitKatalog) > count($nurLokal), true);

// Was beides kennt, darf nicht doppelt erscheinen.
$titel = array_map(static fn ($t): string => $t->title, $mitKatalog);
pruefe('Nichts doppelt', count($titel), count(array_unique($titel)));

// Fällt Discover aus, bleibt der eigene Bestand nutzbar.
$ohneDiscover = new PlexClient(new FakePlexMetadata(FakePlexMetadata::DISCOVER_STUMM), $plexEinstellungen);
pruefe('Ohne Discover findet der Server weiter', count($ohneDiscover->search('Dorn')), 1);
pruefe('Ohne Discover bleibt Fremdes unauffindbar', count($ohneDiscover->search('Nur bei Discover')), 0);

// Und umgekehrt.
$ohneServer = new PlexClient(new FakePlexMetadata(FakePlexMetadata::SERVER_STUMM), $plexEinstellungen);
pruefe('Ein stummer Server legt die Suche nicht lahm',
    count($ohneServer->search('Nur bei Discover')) >= 1, true);

// Das Merkmal darf nicht in den Bildverweis geraten.
$bild = $plex->bildUrl('s:/library/metadata/101/thumb/1');
pruefe('Bilder laufen über Foyer', str_starts_with((string) $bild, '/plex-bild?'), true);
pruefe('Das Plex-Merkmal steht nicht im Verweis',
    str_contains((string) $bild, 'plex-merkmal'), false);

// Ohne eingerichtete Verbindung eine verständliche Meldung.
$aus = new PlexClient(new FakePlexMetadata(), new PlexSettings(
    aktiv: false, host: '', port: 32400, ssl: false, urlBase: '', token: '',
    machineId: '', bibliothekAktualisieren: false, anmeldung: false,
    watchlist: false, mapFrom: '', mapTo: '', clientId: ''
));

try {
    $aus->test();
    pruefe('Abgeschaltete Anbindung fällt auf', 'kein Fehler', 'Fehler erwartet');
} catch (\RuntimeException $fehler) {
    pruefe('Abgeschaltete Anbindung fällt auf',
        str_contains($fehler->getMessage(), 'abgeschaltet'), true);
}

pruefe('Eine geglückte Prüfung nennt die Bibliotheken',
    str_contains($plex->test(), '2 Bibliotheken'), true);

// --- 5  Beide Quellen füllen dieselben Felder -------------------------------

echo "\n== 5  Austauschbarkeit\n";

$tmdb = new TmdbClient(new FakeTmdbHttp(), 'probe', 'de-DE');

/** @var list<MetadataProvider> $anbieter */
$anbieter = [$omdb, $tmdb, $plex];

foreach ($anbieter as $quelle) {
    $name = $quelle::schluessel();

    pruefe("$name meldet einen Schlüssel", $quelle::schluessel() !== '', true);
}

// Dieselben Pflichtfelder müssen bei beiden gefüllt sein.
$ausOmdb = $omdb->movie('tt15239678');
$ausTmdb = $tmdb->search("Chronisten")[0] ?? null;

pruefe('OMDb setzt providerId', $ausOmdb->providerId !== '', true);
pruefe('OMDb setzt die Quelle', $ausOmdb->quelle, 'omdb');
pruefe('TMDB setzt providerId', $ausTmdb !== null && $ausTmdb->providerId !== '', true);
pruefe('TMDB setzt die Quelle', $ausTmdb?->quelle, 'tmdb');
pruefe('TMDB führt die TMDB-Nummer als Querverweis', is_int($ausTmdb?->tmdbId), true);
pruefe('OMDb hat keine TMDB-Nummer', $ausOmdb->tmdbId, null);

// Bilder: OMDb liefert vollständige Adressen, TMDB nur Pfade.
pruefe('OMDb reicht die Adresse durch',
    $omdb->bildUrl('https://bilder.test/x.jpg'), 'https://bilder.test/x.jpg');
pruefe('TMDB baut die Adresse zusammen',
    str_starts_with((string) $tmdb->bildUrl('/x.jpg'), 'https://image.tmdb.org/'), true);
pruefe('Beide geben bei null auch null', [$omdb->bildUrl(null), $tmdb->bildUrl(null)], [null, null]);

// --- 6  Die Fabrik liefert das Eingestellte ---------------------------------

echo "\n== 6  Auswahl der Quelle\n";

$settings = require __DIR__ . '/../config/config.php';
$database = new Database($settings['db']);
$config   = new Config($database, __DIR__ . '/../config/config.php');

$config->saveSetting('metadata_provider_movie', 'omdb');
$config->saveSetting('metadata_provider_series', 'tmdb');
$config->saveSetting('omdb_api_key', 'o-schluessel');
$config->saveSetting('tmdb_api_key', 't-schluessel');

$fabrik = new MetadataFactory($config, new FakeOmdbHttp());

pruefe('Für Filme kommt OMDb', $fabrik->fuer(MediaType::Movie)::schluessel(), 'omdb');
pruefe('Für Serien kommt TMDB', $fabrik->fuer(MediaType::Series)::schluessel(), 'tmdb');
pruefe('Beide gelten als eingerichtet',
    [$fabrik->eingerichtet('omdb'), $fabrik->eingerichtet('tmdb')], [true, true]);

$config->saveSetting('omdb_api_key', '');
pruefe('Ohne Schlüssel gilt sie als nicht eingerichtet', $fabrik->eingerichtet('omdb'), false);

$config->saveSetting('metadata_provider_movie', 'gibtsnicht');
pruefe('Eine unbekannte Quelle fällt auf OMDb zurück',
    $fabrik->schluesselFuer(MediaType::Movie), 'omdb');

pruefe('Die Übersicht nennt alle drei', count(MetadataFactory::uebersicht()), 3);

// --- 5b Was Plex ueber Besetzung und Bewertung hergibt ----------------------

echo "\n== 5b Plex liefert Besetzung und Bewertung\n";

$plexFilm = $plex->movie('s:101');

// Plex nennt seine Bewertungen anders als TMDB — «kritik» und «publikum»
// statt «tmdb». Wer nur nach «tmdb» sieht, zeigt bei einer Plex-Installation
// gar nichts an; genau so war es bis 0.40.1.
pruefe('Plex nennt seine Bewertungen anders',
    array_keys($plexFilm->ratings), ['kritik', 'publikum']);
pruefe('Und liefert Werte', $plexFilm->ratings['publikum']['value'] ?? 0, 9.1);

pruefe('Die Besetzung kommt an', count($plexFilm->people['cast'] ?? []), 3);
pruefe('Mit Name und Rolle',
    [$plexFilm->people['cast'][0]['name'] ?? '', $plexFilm->people['cast'][0]['rolle'] ?? ''],
    ['Erster Darsteller', 'Held']);
// Zwei Sorten von Bildpfaden, und sie duerfen nicht verwechselt werden.
// Darstellerbilder liefert Plex als fertige Adresse auf seinem eigenen
// Bilddienst — bekaeme sie das Herkunftszeichen, entstuende «s:https://...»,
// die Weiterreichung suchte das auf dem Heimserver und faende nichts. Genau
// daran blieben die Darstellerbilder leer, waehrend die Poster ankamen.
pruefe('Eine fertige Adresse bleibt unangetastet',
    (string) ($plexFilm->people['cast'][0]['bild'] ?? ''),
    'https://metadata-static.plex.tv/a/people/abc.jpg');
pruefe('Ein Pfad bekommt das Herkunftszeichen',
    str_starts_with((string) ($plexFilm->people['cast'][1]['bild'] ?? ''), 's:/library/'), true);
// Poster liegen immer auf dem eigenen Server.
pruefe('Das Poster bleibt ein Plex-Pfad',
    str_starts_with((string) ($plexFilm->images['poster'] ?? ''), 's:'), true);
pruefe('Ohne Bild bleibt es leer', $plexFilm->people['cast'][2]['bild'], null);

pruefe('Regie und Drehbuch kommen mit',
    array_column($plexFilm->people['crew'] ?? [], 'aufgabe'), ['Director', 'Screenplay']);

// --- 6b Der Rueckfall auf eine zweite Quelle --------------------------------

echo "\n== 6b Rückfall, wenn die erste Quelle nichts weiss\n";

$config->saveSetting('metadata_provider_movie', 'plex');
$config->saveSetting('metadata_provider_series', 'plex');
$config->saveSetting('omdb_api_key', 'o-schluessel');
$config->saveSetting('plex_enabled', '1');
$config->saveSetting('plex_host', 'plex.test');
$config->saveSetting('plex_token', 'geheim');

$config->saveSetting('metadata_fallback_movie', '');
pruefe('Ohne Eintrag gibt es keinen Rückfall', $fabrik->rueckfallFuer(MediaType::Movie), null);
pruefe('Die Kette ist dann einstufig', $fabrik->ketteFuer(MediaType::Movie), ['plex']);

$config->saveSetting('metadata_fallback_movie', 'tmdb');
pruefe('Eingetragen greift er', $fabrik->rueckfallFuer(MediaType::Movie), 'tmdb');
pruefe('Und die Kette ist zweistufig',
    $fabrik->ketteFuer(MediaType::Movie), ['plex', 'tmdb']);

// Dieselbe Quelle zweimal waere sinnlos und wuerde jede Abfrage verdoppeln.
$config->saveSetting('metadata_fallback_movie', 'plex');
pruefe('Dieselbe Quelle wird verworfen', $fabrik->rueckfallFuer(MediaType::Movie), null);

// Eine Quelle ohne Zugangsdaten ist kein Rueckfall, sondern eine Fehlerquelle.
$config->saveSetting('metadata_fallback_movie', 'tmdb');
$config->saveSetting('tmdb_api_key', '');
pruefe('Ohne Schlüssel taugt sie nicht als Rückfall',
    $fabrik->rueckfallFuer(MediaType::Movie), null);
$config->saveSetting('tmdb_api_key', 't-schluessel');

$config->saveSetting('metadata_fallback_movie', 'gibtsauchnicht');
pruefe('Eine unbekannte Quelle wird übergangen', $fabrik->rueckfallFuer(MediaType::Movie), null);

$config->saveSetting('metadata_fallback_movie', '');
$config->saveSetting('metadata_fallback_series', '');
$config->saveSetting('metadata_provider_movie', 'omdb');
$config->saveSetting('metadata_provider_series', 'tmdb');

// Jede Quelle muss ihren eigenen Client liefern. Genau das ging einmal schief:
// der Prüfknopf in den Einstellungen baute die Clients selbst, kannte Plex
// nicht, landete im Standardzweig bei OMDb und meldete dann einen fehlenden
// OMDb-Schlüssel, obwohl Plex geprüft werden sollte.
foreach ([
    'omdb' => OmdbClient::class,
    'tmdb' => TmdbClient::class,
    'plex' => PlexClient::class,
] as $schluessel => $klasse) {
    pruefe("Die Fabrik liefert für $schluessel die richtige Klasse",
        $fabrik->nach($schluessel)::class, $klasse);
    pruefe("Und $schluessel sagt, was ihr fehlt", $fabrik->wasFehlt($schluessel) !== '', true);
}

pruefe('Jede Quelle nennt etwas anderes',
    count(array_unique(array_map(
        static fn (string $q): string => $fabrik->wasFehlt($q),
        ['omdb', 'tmdb', 'plex']
    ))), 3);

// Vorläufige Werte greifen, ohne gespeichert zu werden.
$config->saveSetting('tmdb_api_key', 'gespeichert');
$vorlaeufig = $fabrik->nach('tmdb', ['tmdb_api_key' => 'nur-zum-pruefen']);
pruefe('Ein vorläufiger Wert greift', $vorlaeufig instanceof TmdbClient, true);
pruefe('Und wird nicht gespeichert', $config->setting('tmdb_api_key'), 'gespeichert');
pruefe('Ein leerer vorläufiger Wert lässt den gespeicherten stehen',
    $fabrik->nach('tmdb', ['tmdb_api_key' => ''])  instanceof TmdbClient, true);

// Plex gilt erst als eingerichtet, wenn die Anbindung auch eingeschaltet ist.
// Sonst meldete die Quelle Bereitschaft und schlüge trotzdem fehl.
$config->saveSetting('plex_host', '127.0.0.1');
$config->saveSetting('plex_token', 'merkmal');
$config->saveSetting('plex_enabled', '0');
pruefe('Abgeschaltetes Plex gilt als nicht eingerichtet', $fabrik->eingerichtet('plex'), false);
$config->saveSetting('plex_enabled', '1');
pruefe('Eingeschaltet und erreichbar gilt als eingerichtet', $fabrik->eingerichtet('plex'), true);
$config->saveSetting('plex_enabled', '0');
$config->saveSetting('plex_host', '');
$config->saveSetting('plex_token', '');

// Plex braucht keinen Schlüssel, aber eine eingerichtete Verbindung.
$config->saveSetting('plex_enabled', '1');
$config->saveSetting('plex_host', '');
pruefe('Ohne Server gilt Plex als nicht eingerichtet', $fabrik->eingerichtet('plex'), false);
$config->saveSetting('plex_host', '127.0.0.1');
$config->saveSetting('plex_token', 'merkmal');
pruefe('Mit Server und Merkmal schon', $fabrik->eingerichtet('plex'), true);
$config->saveSetting('plex_enabled', '0');
$config->saveSetting('plex_host', '');
$config->saveSetting('plex_token', '');

// Aufräumen
$config->saveSetting('metadata_provider_movie', 'omdb');
$config->saveSetting('metadata_provider_series', 'omdb');
$config->saveSetting('omdb_api_key', '');

// --- 7  Vom Abgleich bis zur Bildadresse ------------------------------------

echo "\n== 7  Die ganze Kette\n";

// Der Poster-Filter hing einmal fest an image.tmdb.org und hängte jeden Pfad
// dort an, egal woher er kam. Mit einer anderen Quelle blieb der Bestand
// deshalb bilderlos, obwohl der Abgleich sauber gelaufen war. Geprüft wird
// deshalb nicht nur, dass Pfade ankommen, sondern was daraus für eine Adresse
// wird.
$bildAdresse = static function (?array $bilder, string $urlBase = ''): ?string {
    $pfad = $bilder['poster'] ?? null;

    if (!is_string($pfad) || $pfad === '') {
        return null;
    }

    if (str_starts_with($pfad, 'http://') || str_starts_with($pfad, 'https://')) {
        return $pfad;
    }

    if (preg_match('#^[sd]:#', $pfad) === 1) {
        return $urlBase . '/plex-bild?pfad=' . rawurlencode($pfad);
    }

    return 'https://image.tmdb.org/t/p/w342' . $pfad;
};

$vonPlex = $plex->movie('s:101');
pruefe('Plex liefert einen Bildpfad', $vonPlex->images['poster'] ?? null, 's:/library/metadata/101/thumb/1');
pruefe('Und daraus wird der Umweg über Foyer',
    $bildAdresse($vonPlex->images), '/plex-bild?pfad=s%3A%2Flibrary%2Fmetadata%2F101%2Fthumb%2F1');
pruefe('Mit Unterverzeichnis auch',
    str_starts_with((string) $bildAdresse($vonPlex->images, '/foyer'), '/foyer/plex-bild?'), true);

$vonTmdb = $tmdb->search('Chronisten')[0] ?? null;
pruefe('Ein TMDB-Pfad beginnt mit einem Schrägstrich',
    str_starts_with((string) $vonTmdb?->posterPath, '/'), true);
pruefe('Und wird zu einer TMDB-Adresse',
    str_starts_with((string) $bildAdresse(['poster' => $vonTmdb?->posterPath]), 'https://image.tmdb.org/'), true);

$vonOmdb = $omdb->search('exilant')[0] ?? null;
pruefe('OMDb liefert eine vollständige Adresse',
    str_starts_with((string) $vonOmdb?->posterPath, 'https://'), true);
pruefe('Die unverändert durchgereicht wird',
    $bildAdresse(['poster' => $vonOmdb?->posterPath]), $vonOmdb?->posterPath);

pruefe('Ohne Bild kommt nichts heraus', $bildAdresse(['poster' => '']), null);
pruefe('Und bei fehlendem Schlüssel auch nicht', $bildAdresse([]), null);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
