<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Diagnose\ClientDiagnose;
use App\Diagnose\IndexerDiagnose;
use App\Domain\MediaType;
use App\Indexer\BekannteIndexer;
use App\Metadata\MetadataFactory;

/**
 * Der gefuehrte Weg zu Indexer und Download-Client.
 *
 * Er macht dasselbe wie die Einstellungsseiten, nur in einer Reihenfolge und
 * mit einer Diagnose, die bei einem Fehlschlag sagt, woran es liegt. Wer sich
 * auskennt, geht weiter direkt in die Einstellungen; wer zum ersten Mal einen
 * Indexer anbindet, wird hier an die Hand genommen.
 */
final class WizardController extends AbstractController
{
    /**
     * Der Assistent gehoert zur Installation: einmal danach, dann nie wieder.
     * Er steht in keinem Menue; der Installer fuehrt am Ende zu ihm. Ist die
     * letzte Seite erreicht, ist er zu, und Indexer, Clients und Ordner werden
     * unter Einstellungen gepflegt. Bestehende Installationen hat Migration 032
     * geschlossen, wenn dort schon alles eingerichtet war.
     */
    public const ABGESCHLOSSEN = 'einrichtung_abgeschlossen';

    private function geschlossen(): ?string
    {
        if ($this->config->setting(self::ABGESCHLOSSEN) !== '1') {
            return null;
        }

        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            ? $this->json(['error' => 'Die Einrichtung ist abgeschlossen. Indexer und Clients stehen unter Einstellungen.'], 409)
            : $this->redirect('/');
    }

    public function start(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }

        return $this->render('wizard/start.twig', [
            'nav'      => 'wizard',
            'schritt'  => 'start',
            'indexer'  => (int) $this->database->scalar('SELECT COUNT(*) FROM indexer'),
            'clients'  => (int) $this->database->scalar('SELECT COUNT(*) FROM download_client'),
            'ordner'   => (int) $this->database->scalar('SELECT COUNT(*) FROM root_folder'),
            'metadaten' => $this->metadatenstand(),
        ]);
    }

    /**
     * Wie es um die Metadaten steht.
     *
     * Geprüft wird die eingestellte Quelle und nicht mehr fest TMDB: seit die
     * Quelle wählbar ist, wäre das die falsche Frage. Filme und Serien lassen
     * sich getrennt einstellen, deshalb zählt beides.
     *
     * @return array{bereit:bool, text:string}
     */
    private function metadatenstand(): array
    {
        $fabrik  = new MetadataFactory($this->config, new HttpClient());
        $offen   = [];
        $quellen = [];

        // Ein Enum taugt nicht als Array-Schlüssel, deshalb eine schlichte Liste.
        foreach ([MediaType::Movie, MediaType::Series] as $art) {
            $schluessel = $fabrik->schluesselFuer($art);
            $name       = MetadataFactory::uebersicht()[$schluessel]['name'] ?? strtoupper($schluessel);

            $quellen[$name] = true;

            if (!$fabrik->eingerichtet($schluessel)) {
                $offen[$name] = $fabrik->wasFehlt($schluessel);
            }
        }

        if ($offen === []) {
            return ['bereit' => true, 'text' => implode(' und ', array_keys($quellen))];
        }

        return ['bereit' => false, 'text' => implode(' ', $offen)];
    }

    // --- Indexer -------------------------------------------------------------

    public function indexer(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }

        return $this->render('wizard/indexer.twig', [
            'nav'       => 'wizard',
            'schritt'   => 'indexer',
            'bekannte'  => BekannteIndexer::alle(),
            'vorhanden' => $this->database->all('SELECT id, name, settings FROM indexer ORDER BY id'),
        ]);
    }

    public function pruefeIndexer(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }
        $this->requireCsrf();

        $befund = (new IndexerDiagnose($this->httpClient()))->pruefe(
            $this->param('url'),
            $this->param('api_key')
        );

        return $this->json($befund->alsJson());
    }

    public function speichereIndexer(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }
        $this->requireCsrf();

        $name = $this->param('name');
        $url  = rtrim($this->param('url'), '/');

        if ($name === '' || $url === '') {
            return $this->json(['error' => 'Name und Adresse werden gebraucht.'], 422);
        }

        return $this->anlegen('indexer', 'Einen Indexer', [
            'name'                      => $name,
            'implementation'            => 'newznab',
            'enable_rss'                => 1,
            'enable_auto_search'        => 1,
            'enable_interactive_search' => 1,
            'priority'                  => max(1, min(50, (int) $this->param('priority', '25'))),
            'settings'                  => json_encode([
                'url'     => $url,
                'api_key' => $this->param('api_key'),
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * Legt einen Indexer oder Client an. Ein schon vergebener Name ist kein
     * Absturz, sondern eine Antwort, die man lesen kann.
     *
     * @param array<string, mixed> $werte
     */
    private function anlegen(string $tabelle, string $was, array $werte): string
    {
        try {
            $id = $this->database->insert($tabelle, $werte);
        } catch (\PDOException $fehler) {
            return $this->json([
                'error' => str_contains($fehler->getMessage(), '1062')
                    ? "{$was} namens «{$werte['name']}» gibt es schon."
                    : $fehler->getMessage(),
            ], 409);
        }

        return $this->json(['status' => 'gespeichert', 'id' => $id], 201);
    }

    // --- Download-Client ------------------------------------------------------

    public function client(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }

        return $this->render('wizard/client.twig', [
            'nav'       => 'wizard',
            'schritt'   => 'client',
            'vorhanden' => $this->database->all('SELECT id, name, implementation FROM download_client ORDER BY id'),
        ]);
    }

    public function pruefeClient(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }
        $this->requireCsrf();

        $befund = (new ClientDiagnose($this->httpClient()))->pruefe(
            $this->param('implementation', 'sabnzbd'),
            [
                'host'            => $this->param('host', '127.0.0.1'),
                'port'            => (int) $this->param('port', '8080'),
                'use_ssl'         => $this->param('use_ssl') !== '',
                'url_base'        => $this->param('url_base'),
                'api_key'         => $this->param('api_key'),
                'username'        => $this->param('username'),
                'password'        => (string) ($_POST['password'] ?? ''),
                'movie_category'  => $this->param('movie_category'),
                'series_category' => $this->param('series_category'),
            ]
        );

        return $this->json($befund->alsJson());
    }

    public function speichereClient(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }
        $this->requireCsrf();

        $name = $this->param('name');

        if ($name === '') {
            return $this->json(['error' => 'Ein Name wird gebraucht.'], 422);
        }

        $art = in_array($this->param('implementation'), ['sabnzbd', 'nzbget'], true)
            ? $this->param('implementation') : 'sabnzbd';

        return $this->anlegen('download_client', 'Einen Client', [
            'name'             => $name,
            'implementation'   => $art,
            'enabled'          => 1,
            'priority'         => 1,
            'remove_completed' => 1,
            'remove_failed'    => 1,
            'settings'         => json_encode([
                'host'            => $this->param('host', '127.0.0.1'),
                'port'            => (int) $this->param('port', '8080'),
                'use_ssl'         => $this->param('use_ssl') !== '',
                'url_base'        => $this->param('url_base'),
                'api_key'         => $this->param('api_key'),
                'username'        => $this->param('username'),
                'password'        => (string) ($_POST['password'] ?? ''),
                'movie_category'  => $this->param('movie_category', 'filme'),
                'series_category' => $this->param('series_category', 'serien'),
            ], JSON_UNESCAPED_SLASHES),
        ]);
    }

    // --- Abschluss -------------------------------------------------------------

    public function fertig(): string
    {
        $this->requireRole('admin');

        if (($zu = $this->geschlossen()) !== null) {
            return $zu;
        }

        // Wer hier ankommt, ist durch. Ab jetzt ist der Assistent zu; die erste
        // Suche von dieser Seite aus geht noch.
        $this->config->saveSetting(self::ABGESCHLOSSEN, '1');

        return $this->render('wizard/fertig.twig', [
            'nav'     => 'wizard',
            'schritt' => 'fertig',
            'indexer' => $this->database->all('SELECT name FROM indexer ORDER BY id'),
            'clients' => $this->database->all('SELECT name, implementation FROM download_client ORDER BY id'),
            'wanted'  => (int) $this->database->scalar(
                'SELECT COUNT(*) FROM media_unit u JOIN media_item i ON i.id = u.item_id
                  WHERE u.monitored = 1 AND i.monitored = 1
                    AND (u.air_date IS NULL OR u.air_date <= CURDATE())
                    AND NOT EXISTS (SELECT 1 FROM unit_file uf WHERE uf.unit_id = u.id)'
            ),
        ]);
    }

    public function ersteSuche(): string
    {
        $this->darfAendern('admin');

        return $this->json([
            'id' => $this->queue->push('SearchWanted', [], priority: 1),
        ], 202);
    }

    protected function httpClient(): HttpClientInterface
    {
        return new HttpClient();
    }
}
