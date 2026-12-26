<?php

declare(strict_types=1);

/**
 * Prueft die Diagnose des Assistenten.
 *
 * Der Schwerpunkt liegt auf den kranken Faellen: dass eine funktionierende
 * Verbindung erkannt wird, ist die leichte Uebung. Dass ein abgelehnter
 * Schluessel, eine Weboberflaeche statt einer Schnittstelle und ein von hier
 * aus unerreichbarer Ablageordner jeweils als das erkannt werden, was sie
 * sind, ist der eigentliche Zweck.
 *
 * Aufruf: php tests/diagnose_test.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/doubles/FakeGegenstelle.php';

use App\Diagnose\Befund;
use App\Diagnose\ClientDiagnose;
use App\Diagnose\IndexerDiagnose;
use App\Diagnose\Stufe;
use App\Core\TlsProbe;
use App\Core\Zertifikate;
use App\Web\Anfrage;
use App\Indexer\BekannteIndexer;
use App\Testing\FakeGegenstelle;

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

/** Die Meldung der Stufe mit diesem Namen. */
function stufe(Befund $befund, string $name): ?Stufe
{
    foreach ($befund->stufen as $s) {
        if ($s->name === $name) {
            return $s;
        }
    }

    return null;
}

// --- 1  Indexer: der gesunde Fall -----------------------------------------

echo "\n== 1  Indexer, wenn alles stimmt\n";

$befund = (new IndexerDiagnose(new FakeGegenstelle()))->pruefe('https://indexer.test', 'geheimer-schluessel');

pruefe('Die Prüfung gelingt', $befund->gelungen(), true);
pruefe('Sechs Stufen durchlaufen', count($befund->stufen), 6);
pruefe('Der Indexer wird erkannt',
    str_contains(stufe($befund, 'Newznab-Schnittstelle')?->meldung ?? '', 'Testindexer'), true);
pruefe('Kategorien für Filme und Serien',
    stufe($befund, 'Kategorien')?->ergebnis, Stufe::OK);
pruefe('Die Probeabfrage liefert Ergebnisse',
    str_contains(stufe($befund, 'Probeabfrage')?->meldung ?? '', '5 Ergebnisse'), true);
pruefe('Es wurde ein Protokoll mitgeschrieben', count($befund->aufrufe) >= 3, true);

// --- 2  Der Schlüssel wird nicht maskiert vergessen ------------------------

echo "\n== 2  Geheimnisse im Protokoll\n";

$imProtokoll = implode(' ', array_map(static fn ($a) => $a->url . ' ' . $a->auszug, $befund->aufrufe));

pruefe('Der Schlüssel steht nicht im Protokoll',
    str_contains($imProtokoll, 'geheimer-schluessel'), false);
pruefe('An seiner Stelle stehen Sterne', str_contains($imProtokoll, '********'), true);
pruefe('Die Adresse steht noch da', str_contains($imProtokoll, 'indexer.test'), true);

// --- 3  Indexer: die kranken Fälle -----------------------------------------

echo "\n== 3  Indexer, wenn etwas klemmt\n";

$fehlerhaft = new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::FALSCHER_SCHLUESSEL));
$befund     = $fehlerhaft->pruefe('https://indexer.test', 'falsch');

// Die erste gescheiterte Stufe, an der es zu klemmen anfing.
$erstesProblem = static function (\App\Diagnose\Befund $b): ?\App\Diagnose\Stufe {
    foreach ($b->stufen as $stufe) {
        if ($stufe->gescheitert()) {
            return $stufe;
        }
    }

    return null;
};

pruefe('Ein abgelehnter Schlüssel lässt die Prüfung scheitern', $befund->gelungen(), false);
pruefe('Es klemmt beim Schlüssel', $erstesProblem($befund)?->name, 'Schlüssel');
pruefe('Der Fehlercode wird übersetzt',
    str_contains($erstesProblem($befund)?->rat ?? '', 'API-Schlüssel'), true);

$befund = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::KONTINGENT_ERSCHOEPFT)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Ein erschöpftes Kontingent wird als solches erklärt',
    str_contains($erstesProblem($befund)?->rat ?? '', 'Kontingent an Abfragen'), true);

$befund = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::HTML_STATT_XML)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Eine HTML-Seite wird erkannt', $erstesProblem($befund)?->name, 'Newznab-Schnittstelle');
pruefe('Und richtig gedeutet',
    str_contains($erstesProblem($befund)?->rat ?? '', 'Weboberfläche'), true);

$befund = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::KEINE_VERBINDUNG)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Ein unauflösbarer Name wird erkannt', $erstesProblem($befund)?->name, 'Erreichbarkeit');
pruefe('Mit einem Rat zur Namensauflösung',
    str_contains($erstesProblem($befund)?->rat ?? '', 'auflösen'), true);

$befund = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::OHNE_KATEGORIEN)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Ein Indexer ohne brauchbare Kategorien fällt durch', $befund->gelungen(), false);

$befund = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::OHNE_SERIEN)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Nur Filme ist ein Hinweis, kein Fehler', $befund->gelungen(), true);
pruefe('Und wird benannt', stufe($befund, 'Kategorien')?->ergebnis, Stufe::HINWEIS);

// --- 4  Häufige Eingabefehler ----------------------------------------------

echo "\n== 4  Häufige Eingabefehler\n";

$befund = (new IndexerDiagnose(new FakeGegenstelle()))->pruefe('indexer.test', 'gueltig');
pruefe('Eine Adresse ohne Schema wird abgelehnt', $erstesProblem($befund)?->name, 'Adresse');

$befund = (new IndexerDiagnose(new FakeGegenstelle()))->pruefe('https://indexer.test/api', 'gueltig');
pruefe('Ein angehängtes /api wird abgeschnitten', $befund->gefunden['url'] ?? '', 'https://indexer.test');
pruefe('Und die Prüfung gelingt trotzdem', $befund->gelungen(), true);
pruefe('Mit einem Hinweis darauf', stufe($befund, 'Adresse')?->ergebnis, Stufe::HINWEIS);

$befund = (new IndexerDiagnose(new FakeGegenstelle()))->pruefe('https://indexer.test', '');
pruefe('Ein fehlender Schlüssel wird benannt', $erstesProblem($befund)?->name, 'Schlüssel');

// --- 3b  Gesichert oder nicht -----------------------------------------------

echo "\n== 3b  Erkennung der Verbindungsart\n";

// Der Reinfall: Apache lässt HTTPS bei einer ungesicherten Verbindung weg,
// IIS setzt es auf die Zeichenkette "off". Wer nur auf Vorhandensein prüft,
// hält dort jede Verbindung für gesichert — und baut zurückführende Adressen
// mit https://, wo nichts lauscht, und setzt Cookies auf secure, die der
// Browser dann nie zurückschickt.
$umgebung = static function (array $werte): void {
    $_SERVER = $werte;
};

$umgebung(['HTTPS' => 'off', 'HTTP_HOST' => '127.0.0.1', 'SERVER_PORT' => '80']);
pruefe('IIS mit «off» gilt als ungesichert', Anfrage::istGesichert(), false);
pruefe('Und die Adresse wird http', Anfrage::adresse('/plex'), 'http://127.0.0.1/plex');

$umgebung(['HTTPS' => 'on', 'HTTP_HOST' => 'foyer.test', 'SERVER_PORT' => '443']);
pruefe('IIS mit «on» gilt als gesichert', Anfrage::istGesichert(), true);

$umgebung(['HTTP_HOST' => '127.0.0.1', 'SERVER_PORT' => '80']);
pruefe('Apache ohne HTTPS gilt als ungesichert', Anfrage::istGesichert(), false);

$umgebung(['HTTPS' => '1', 'HTTP_HOST' => 'foyer.test', 'SERVER_PORT' => '443']);
pruefe('Apache mit HTTPS gilt als gesichert', Anfrage::istGesichert(), true);

$umgebung(['HTTP_HOST' => 'foyer.test', 'SERVER_PORT' => '443']);
pruefe('Port 443 allein genügt', Anfrage::istGesichert(), true);

$umgebung(['HTTPS' => 'off', 'HTTP_X_FORWARDED_PROTO' => 'https',
           'HTTP_HOST' => 'foyer.test', 'SERVER_PORT' => '80']);
pruefe('Hinter einem Proxy zählt die Kopfzeile', Anfrage::istGesichert(), true);

$umgebung(['HTTPS' => 'off', 'HTTP_HOST' => '127.0.0.1:8080', 'SERVER_PORT' => '8080']);
pruefe('Ein abweichender Port bleibt erhalten',
    Anfrage::adresse('/plex'), 'http://127.0.0.1:8080/plex');

$umgebung(['HTTPS' => 'off', 'SERVER_NAME' => 'server', 'SERVER_PORT' => '8080']);
pruefe('Ohne Host-Kopfzeile aus Name und Port',
    Anfrage::adresse('/plex'), 'http://server:8080/plex');

$umgebung(['HTTPS' => 'off', 'HTTP_HOST' => '127.0.0.1', 'SERVER_PORT' => '80']);
pruefe('Ein Unterverzeichnis wird berücksichtigt',
    Anfrage::adresse('/plex', '/foyer'), 'http://127.0.0.1/foyer/plex');

// --- 4a  Fehlende Wurzelzertifikate -----------------------------------------

echo "\n== 4a  Fehlende Wurzelzertifikate\n";

// Unter Windows liefert PHP kein Bündel mit. Ohne eingetragenes Bündel
// scheitert alles Ausgehende, und der Fehler sieht an jeder Stelle anders aus.
pruefe('Die Windows-Meldung wird erkannt',
    TlsProbe::istZertifikatsfehler(
        'SSL certificate OpenSSL verify result: unable to get local issuer certificate (20)'
    ), true);
pruefe('Auch die von curl',
    TlsProbe::istZertifikatsfehler('SSL certificate problem: unable to get local issuer certificate'), true);
pruefe('Auch ein selbst ausgestelltes',
    TlsProbe::istZertifikatsfehler('self signed certificate in certificate chain'), true);
pruefe('Ein Namensfehler ist keiner',
    TlsProbe::istZertifikatsfehler('Could not resolve host: indexer.test'), false);
pruefe('Ein abgewiesener Port ebenfalls nicht',
    TlsProbe::istZertifikatsfehler('Connection refused'), false);

pruefe('Der Rat nennt cacert.pem', str_contains(TlsProbe::rat(), 'cacert.pem'), true);

// --- Das beigelegte Bündel --------------------------------------------------

pruefe('Ein Bündel liegt bei', is_file(Zertifikate::beigelegtes()), true);
pruefe('Es enthält Zertifikate',
    substr_count((string) file_get_contents(Zertifikate::beigelegtes()), 'BEGIN CERTIFICATE') > 100, true);
pruefe('Sein Stand ist ablesbar', Zertifikate::stand() !== null, true);
pruefe('Und nicht in der Zukunft', Zertifikate::stand() <= time() + 86400, true);
pruefe('Und noch nicht veraltet', Zertifikate::veraltet(), false);
pruefe('Die Herkunft wird benannt', Zertifikate::herkunft() !== '', true);

// Vorrang hat, was auf dem Server steht. Ein beigelegtes Bündel altert; ein
// vom System gepflegtes nicht. Hier gibt es eines, also darf das beigelegte
// nicht zum Zuge kommen.
if (is_file((string) (openssl_get_cert_locations()['default_cert_file'] ?? ''))) {
    pruefe('Bei vorhandenem Systembündel bleibt das beigelegte liegen',
        Zertifikate::istBeigelegtes(), false);
}
pruefe('Und curl.cainfo', str_contains(TlsProbe::rat(), 'curl.cainfo'), true);
pruefe('Und rät ausdrücklich vom Abschalten ab',
    str_contains(TlsProbe::rat(), 'abzuschalten ist keine'), true);

// An beiden Stellen, an denen es auftreten kann, muss der Rat ankommen.
$zert = (new IndexerDiagnose(new FakeGegenstelle(FakeGegenstelle::ZERTIFIKAT)))
    ->pruefe('https://indexer.test', 'gueltig');
pruefe('Der Indexer meldet es als Erreichbarkeitsproblem',
    $erstesProblem($zert)?->name, 'Erreichbarkeit');
pruefe('Mit dem Rat zum Zertifikatsbündel',
    str_contains($erstesProblem($zert)?->rat ?? '', 'cacert.pem'), true);

$zertClient = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::ZERTIFIKAT)))
    ->pruefe('sabnzbd', ['host' => '127.0.0.1', 'port' => 8080, 'api_key' => 'x']);
pruefe('Der Download-Client ebenso',
    str_contains($erstesProblem($zertClient)?->rat ?? '', 'cacert.pem'), true);

// --- 4b  Der Katalog bekannter Indexer --------------------------------------

echo "\n== 4b  Bekannte Indexer\n";

$katalog = BekannteIndexer::alle();

pruefe('Der Katalog ist nicht leer', count($katalog) > 0, true);

$fehlerhaft = [];

foreach ($katalog as $schluessel => $angabe) {
    if ($angabe['name'] === '' || $angabe['url'] === '') {
        $fehlerhaft[] = "$schluessel: Name oder Adresse fehlt";
    }

    if (!str_starts_with($angabe['url'], 'https://')) {
        $fehlerhaft[] = "$schluessel: Adresse ohne https";
    }

    // Ein angehängtes /api ist der häufigste Fehler beim Abtippen. Im Katalog
    // darf er nicht stehen, denn Foyer hängt es selbst an.
    if (preg_match('#/api/?$#', $angabe['url']) === 1) {
        $fehlerhaft[] = "$schluessel: Adresse endet auf /api";
    }

    if (rtrim($angabe['url'], '/') !== $angabe['url']) {
        $fehlerhaft[] = "$schluessel: Adresse endet auf einem Schrägstrich";
    }
}

pruefe('Alle Einträge sind wohlgeformt', $fehlerhaft, []);

pruefe('Ein unbekannter Schlüssel liefert nichts', BekannteIndexer::alle()['gibtsnicht'] ?? null, null);
pruefe('Ein bekannter liefert die Adresse',
    BekannteIndexer::alle()['nzbgeek']['url'] ?? '', 'https://api.nzbgeek.info');

// --- 5  SABnzbd -------------------------------------------------------------

echo "\n== 5  SABnzbd\n";

$ordner = sys_get_temp_dir() . '/foyer-ablage-test';
@mkdir($ordner, 0o775, true);

$einstellungen = [
    'host' => '127.0.0.1', 'port' => 8080, 'use_ssl' => false, 'url_base' => '',
    'api_key' => 'sab-geheim-123', 'movie_category' => 'filme', 'series_category' => 'serien',
];

$befund = (new ClientDiagnose(new FakeGegenstelle(ablageordner: $ordner)))
    ->pruefe('sabnzbd', $einstellungen);

pruefe('Die Prüfung gelingt', $befund->gelungen(), true);
pruefe('Die Version wird erkannt',
    str_contains(stufe($befund, 'Erreichbarkeit')?->meldung ?? '', '4.2.3'), true);
pruefe('Die Kategorien passen', stufe($befund, 'Kategorien')?->ergebnis, Stufe::OK);
pruefe('Der Ablageordner ist erreichbar', stufe($befund, 'Ablageordner')?->ergebnis, Stufe::OK);
pruefe('Der Schlüssel steht nicht im Protokoll',
    str_contains(implode(' ', array_map(static fn ($a) => $a->url, $befund->aufrufe)), 'sab-geheim-123'),
    false);

$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::FALSCHER_SCHLUESSEL)))
    ->pruefe('sabnzbd', $einstellungen);
pruefe('Ein falscher Schlüssel fällt auf', $erstesProblem($befund)?->name, 'Schlüssel');
pruefe('Mit dem Hinweis auf den nur lesenden Schlüssel',
    str_contains($erstesProblem($befund)?->rat ?? '', 'nur lesenden'), true);

$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::ANGEHALTEN, $ordner)))
    ->pruefe('sabnzbd', $einstellungen);
pruefe('Ein angehaltener Client ist ein Hinweis', stufe($befund, 'Betriebszustand')?->ergebnis, Stufe::HINWEIS);
pruefe('Aber kein Fehler', $befund->gelungen(), true);

$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::OHNE_KATEGORIEN, $ordner)))
    ->pruefe('sabnzbd', $einstellungen);
pruefe('Fehlende Kategorien werden benannt', stufe($befund, 'Kategorien')?->ergebnis, Stufe::HINWEIS);
pruefe('Mit Angabe der vorhandenen',
    str_contains(stufe($befund, 'Kategorien')?->rat ?? '', 'default'), true);

// Der wichtigste Fall überhaupt.
$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::FREMDER_ORDNER)))
    ->pruefe('sabnzbd', $einstellungen);
pruefe('Ein unerreichbarer Ablageordner ist ein Fehler',
    stufe($befund, 'Ablageordner')?->ergebnis, Stufe::FEHLER);
pruefe('Die Prüfung scheitert daran', $befund->gelungen(), false);
pruefe('Mit der Erklärung, warum das später auffällt',
    str_contains(stufe($befund, 'Ablageordner')?->rat ?? '', 'nichts importiert'), true);

// --- 6  NZBGet ---------------------------------------------------------------

echo "\n== 6  NZBGet\n";

$nzbget = [
    'host' => '127.0.0.1', 'port' => 6789, 'use_ssl' => false, 'url_base' => '',
    'username' => 'nzbget', 'password' => 'nzb-kennwort-lang',
];

$befund = (new ClientDiagnose(new FakeGegenstelle(ablageordner: $ordner)))->pruefe('nzbget', $nzbget);

pruefe('Die Prüfung gelingt', $befund->gelungen(), true);
pruefe('Die Version wird erkannt',
    str_contains(stufe($befund, 'Erreichbarkeit')?->meldung ?? '', '21.1'), true);
pruefe('Der Ablageordner wird geprüft', stufe($befund, 'Ablageordner')?->ergebnis, Stufe::OK);
pruefe('Das Kennwort steht nicht im Protokoll',
    str_contains(implode(' ', array_map(static fn ($a) => $a->url . $a->auszug, $befund->aufrufe)),
        'nzb-kennwort-lang'),
    false);

$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::FALSCHER_SCHLUESSEL)))
    ->pruefe('nzbget', $nzbget);
pruefe('Abgelehnte Zugangsdaten fallen auf', $erstesProblem($befund)?->name, 'Zugangsdaten');

$befund = (new ClientDiagnose(new FakeGegenstelle(FakeGegenstelle::KEINE_VERBINDUNG)))
    ->pruefe('nzbget', $nzbget);
pruefe('Ein abgewiesener Port wird erklärt',
    str_contains($erstesProblem($befund)?->rat ?? '', 'lauscht'), true);

@rmdir($ordner);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
