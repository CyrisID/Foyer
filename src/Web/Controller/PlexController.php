<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpClient;
use App\Core\HttpClientInterface;
use App\Core\Logger;
use App\Plex\PinSiegel;
use App\Plex\PlexServerClient;
use App\Plex\PlexSettings;
use App\Plex\PlexTvClient;
use App\Task\CommandQueue;
use App\Web\Anfrage;
use App\Web\Auth;
use App\Web\Csrf;
use Twig\Environment;

/**
 * Plex: Einstellungen, Anmeldung und Nutzerübernahme.
 *
 * Die Anmeldung läuft über das PIN-Verfahren. Foyer bekommt das Plex-Kennwort
 * dabei nie zu sehen; es fordert eine Kennung an, schickt den Benutzer damit
 * zu Plex und fragt anschliessend nach, ob er sie eingelöst hat.
 *
 * Wer sich so anmeldet, muss auf dem eigenen Server freigegeben sein. Sonst
 * könnte sich jeder mit einem beliebigen Plex-Konto Zutritt verschaffen.
 */
final class PlexController extends AbstractController
{
    private const PIN_COOKIE = 'foyer_plex_pin';

    /**
     * @param HttpClientInterface|null $http Nur fuer Tests: ein Doppel statt
     *        plex.tv. Der Front-Controller laesst es weg.
     */
    public function __construct(
        Database $database,
        Config $config,
        Environment|\Closure $twig,
        Auth $auth,
        Csrf $csrf,
        CommandQueue $queue,
        string $urlBase,
        private readonly ?HttpClientInterface $http = null,
    ) {
        parent::__construct($database, $config, $twig, $auth, $csrf, $queue, $urlBase);
    }

    // --- Einstellungen ------------------------------------------------------

    public function settings(): string
    {
        $this->requireRole('admin');

        $einstellungen = PlexSettings::aus($this->config);
        $bibliotheken  = [];
        $fehler        = null;

        if ($einstellungen->serverErreichbar()) {
            try {
                $bibliotheken = $this->serverClient($einstellungen)->bibliotheken();
            } catch (\Throwable $problem) {
                $fehler = $problem->getMessage();
            }
        }

        return $this->render('settings/plex.twig', [
            'nav'          => 'settings',
            'bereich'      => 'plex',
            'saved'        => $this->param('gespeichert') !== '',
            'meldung'      => $this->param('meldung'),
            'fehler'       => $this->param('fehler') ?: $fehler,
            'plex'         => $einstellungen,
            'watchlist_staffeln' => (string) $this->config->setting('plex_watchlist_staffeln', 'erste'),
            'bibliotheken' => $bibliotheken,
            'verknuepft'   => $this->database->all(
                'SELECT id, username, display_name, role, plex_username
                   FROM app_user WHERE plex_id IS NOT NULL ORDER BY username'
            ),
        ]);
    }

    public function saveSettings(): string
    {
        $this->darfAendern('admin');

        foreach (['plex_host', 'plex_port', 'plex_url_base', 'plex_map_from', 'plex_map_to'] as $name) {
            $this->config->saveSetting($name, $this->param(str_replace('plex_', '', $name)));
        }

        foreach (['plex_enabled', 'plex_ssl', 'plex_update_library', 'plex_login_enabled', 'plex_watchlist'] as $schalter) {
            $this->config->saveSetting(
                $schalter,
                $this->param(str_replace('plex_', '', $schalter)) !== '' ? '1' : '0'
            );
        }

        // Nur, was die Auswahl anbietet; alles andere gilt als «erste».
        $staffeln = $this->param('watchlist_staffeln', 'erste');
        $this->config->saveSetting(
            'plex_watchlist_staffeln',
            in_array($staffeln, ['erste', 'neueste', 'alle'], true) ? $staffeln : 'erste'
        );

        return $this->redirect('/einstellungen/plex?gespeichert=1');
    }

    public function test(): string
    {
        $this->darfAendern('admin');

        $einstellungen = $this->ausFormular();

        try {
            $client  = $this->serverClient($einstellungen);
            $meldung = $client->test();

            // Die Serverkennung wird gebraucht, um zu prüfen, wem der Server
            // freigegeben ist. Sie ändert sich nie, also gleich merken.
            $this->config->saveSetting('plex_machine_id', $client->machineId());

            return $this->json(['ok' => true, 'message' => $meldung]);
        } catch (\Throwable $fehler) {
            return $this->json(['ok' => false, 'message' => $fehler->getMessage()]);
        }
    }

    // --- Verbindung des eigenen Kontos --------------------------------------

    /**
     * Der Administrator verbindet sein eigenes Plex-Konto. Dessen Merkmal ist
     * zugleich das des Servers: nur der Besitzer darf nachsehen, wem er
     * freigegeben hat.
     */
    public function connect(): string
    {
        $this->requireRole('admin');

        return $this->pinStarten('/einstellungen/plex/verbunden', '/einstellungen/plex');
    }

    public function connected(): string
    {
        $this->requireRole('admin');

        $merkmal = $this->pinEinloesen();

        if ($merkmal === null) {
            return $this->redirect('/einstellungen/plex?fehler='
                . urlencode('Die Anmeldung bei Plex wurde nicht abgeschlossen.'));
        }

        try {
            $konto = $this->tvClient()->konto($merkmal);
        } catch (\Throwable $fehler) {
            return $this->redirect('/einstellungen/plex?fehler=' . urlencode($fehler->getMessage()));
        }

        $this->config->saveSetting('plex_token', $merkmal);

        $this->database->update('app_user', [
            'plex_id'       => $konto['id'],
            'plex_username' => $konto['username'],
            'plex_token'    => $merkmal,
        ], 'id = ?', [(int) $this->auth->user()['id']]);

        return $this->redirect('/einstellungen/plex?meldung='
            . urlencode("Verbunden als {$konto['username']}."));
    }

    // --- Nutzerübernahme -----------------------------------------------------

    public function importUsers(): string
    {
        $this->darfAendern('admin');

        $einstellungen = PlexSettings::aus($this->config);

        if ($einstellungen->token === '') {
            return $this->json(['error' => 'Verbinde zuerst dein eigenes Plex-Konto.'], 409);
        }

        try {
            $konten = $this->tvClient()->freigegebeneKonten($einstellungen->token, $einstellungen->machineId);
        } catch (\Throwable $fehler) {
            return $this->json(['error' => $fehler->getMessage()], 502);
        }

        $neu       = 0;
        $bekannt   = 0;
        $ohneZugang = 0;

        foreach ($konten as $konto) {
            if (!$konto['server']) {
                $ohneZugang++;
                continue;
            }

            if ($this->database->scalar('SELECT id FROM app_user WHERE plex_id = ?', [$konto['id']]) !== null) {
                $bekannt++;
                continue;
            }

            $this->database->insert('app_user', [
                'username'      => $this->freierName($konto['username']),
                'display_name'  => $konto['username'],
                // Konten aus Plex melden sich über Plex an. Der Hash ist
                // Pflichtfeld, aber bewusst so gesetzt, dass er nie passt.
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'role'          => 'requester',
                'plex_id'       => $konto['id'],
                'plex_username' => $konto['username'],
            ]);

            $neu++;
        }

        // Damit sich die übernommenen Konten auch anmelden können.
        if ($neu > 0) {
            $this->config->saveSetting('plex_login_enabled', '1');
        }

        return $this->json([
            'status'  => 'fertig',
            'message' => sprintf(
                '%d übernommen, %d bereits bekannt, %d ohne Zugang zu diesem Server.',
                $neu, $bekannt, $ohneZugang
            ),
        ]);
    }

    // --- Anmeldung -----------------------------------------------------------

    public function login(): string
    {
        if (!PlexSettings::aus($this->config)->anmeldung) {
            return $this->redirect('/login');
        }

        return $this->pinStarten('/login/plex/rueckkehr', '/login');
    }

    public function loginReturn(): string
    {
        $einstellungen = PlexSettings::aus($this->config);

        if (!$einstellungen->anmeldung) {
            return $this->redirect('/login');
        }

        $merkmal = $this->pinEinloesen();

        if ($merkmal === null) {
            return $this->anmeldeFehler('Die Anmeldung bei Plex wurde nicht abgeschlossen.');
        }

        try {
            $konto = $this->tvClient()->konto($merkmal);
        } catch (\Throwable $fehler) {
            return $this->anmeldeFehler($fehler->getMessage());
        }

        $benutzer = $this->database->one('SELECT * FROM app_user WHERE plex_id = ?', [$konto['id']]);

        // Bei jeder Anmeldung, nicht nur bei der ersten. Bis 0.8.19 wurde nur
        // ein unbekanntes Konto geprueft; wem der Besitzer die Freigabe danach
        // entzog, der kam weiter herein, bis sein Konto in Foyer geloescht war.
        $zugang = $einstellungen->token === '' ? false : $this->hatZugang($einstellungen, $konto['id']);

        if ($zugang === null) {
            return $this->anmeldeFehler(
                'Plex konnte den Zugang gerade nicht bestätigen. Versuch es gleich noch einmal.'
            );
        }

        if (!$zugang) {
            if ($benutzer !== null) {
                $this->logger()->warn(sprintf(
                    'Plex-Anmeldung von «%s» abgewiesen: keine Freigabe für diesen Server.',
                    $konto['username']
                ));
            }

            return $this->anmeldeFehler('Dieses Plex-Konto hat keinen Zugang zu diesem Server.');
        }

        if ($benutzer === null) {
            $id = $this->database->insert('app_user', [
                'username'      => $this->freierName($konto['username']),
                'display_name'  => $konto['username'],
                'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                'role'          => 'requester',
                'plex_id'       => $konto['id'],
                'plex_username' => $konto['username'],
            ]);

            $benutzer = $this->database->one('SELECT * FROM app_user WHERE id = ?', [$id]);
            $this->logger()->info("Neues Konto aus Plex angelegt: {$konto['username']}.");
        }

        // Das Merkmal jedes Mal auffrischen, damit die Merkliste weiter
        // abrufbar bleibt; Plex tauscht es gelegentlich aus.
        $this->database->update('app_user', [
            'plex_token'    => $merkmal,
            'plex_username' => $konto['username'],
            'last_login'    => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int) $benutzer['id']]);

        $this->auth->startSession((int) $benutzer['id']);

        return $this->redirect('/');
    }

    /**
     * Reicht ein Bild von Plex durch.
     *
     * Ohne diesen Umweg stünde das Plex-Merkmal in jedem Bildverweis und damit
     * im Quelltext jeder Seite. So bleibt es auf dem Server.
     */
    public function bild(): string
    {
        $pfad    = $this->param('pfad');
        $treffer = \App\Plex\PlexBild::pruefe($pfad);

        // Nur Bildpfade von Plex (siehe App\Plex\PlexBild). Bis 0.8.10 ging
        // jeder Pfad durch, und Foyer reichte mit dem Merkmal des Besitzers
        // auch Konten und laufende Wiedergaben an jeden Angemeldeten weiter.
        if ($treffer === null) {
            http_response_code(400);

            return '';
        }

        [$woher, $bildpfad] = $treffer;

        // Auf eine Handvoll Stufen festgelegt, nicht frei waehlbar: sonst
        // legte jede krumme Zahl eine eigene Datei an, und der
        // Zwischenspeicher fuellte sich mit Fassungen desselben Bildes.
        $breite = \App\Plex\PlexBild::breite((int) ($_GET['breite'] ?? 0));

        /*
         * Zwischenspeicher auf der Platte.
         *
         * Bisher lief jede Anfrage durch PHP zum Plex-Server. Der Browser
         * behielt das Bild einen Tag; danach — und auf jedem weiteren Gerät —
         * begann alles von vorn. Eine Bestandsseite mit fünfzig Postern sind
         * fünfzig Anfragen an einen Server, der im Zweifel gerade
         * transkodiert.
         *
         * Der Schlüssel ist der ganze Pfad. Plex hängt an seine Bildpfade
         * einen Zeitstempel, der sich ändert, sobald das Bild wechselt — der
         * Pfad benennt also den Inhalt, nicht nur den Ort. Deshalb darf hier
         * beliebig lange aufgehoben werden, ohne dass jemand ein altes Bild
         * zu sehen bekommt.
         */
        $abgel = \App\Plex\PlexBild::ablage(dirname(__DIR__, 3), $pfad, $breite);
        $name  = basename($abgel);

        if (is_file($abgel)) {
            $inhalt = (string) file_get_contents($abgel);
            $typ    = \App\Plex\PlexBild::bildtyp($inhalt);

            if ($typ !== null) {
                \App\Plex\PlexBild::kopf($inhalt, $bildpfad, $name, $typ);

                return $inhalt;
            }
        }

        $einstellungen = PlexSettings::aus($this->config);

        try {
            // Plex verkleinert selbst. Der Umweg ueber /photo/:/transcode
            // kostet den Server einmal Rechenzeit und spart danach bei jedem
            // Abruf das Vielfache an Uebertragung — besonders von auswaerts.
            $quelle = $breite > 0 && $woher === 's'
                ? $einstellungen->url('photo/:/transcode?' . http_build_query([
                    'width'     => $breite,
                    'height'    => (int) round($breite * 1.5),
                    'minSize'   => 1,
                    'upscale'   => 0,
                    'url'       => $bildpfad,
                ]))
                : $einstellungen->url(ltrim($bildpfad, '/'));

            $antwort = $woher === 's'
                ? $this->httpClient()->get(
                    $quelle,
                    ['X-Plex-Token' => $einstellungen->token]
                )
                : $this->httpClient()->get(
                    'https://discover.provider.plex.tv' . $bildpfad,
                    [],
                    ['X-Plex-Token: ' . $einstellungen->token]
                );
        } catch (\Throwable) {
            http_response_code(502);

            return '';
        }

        if (!$antwort->isSuccess()) {
            http_response_code($antwort->status);

            return '';
        }

        // Nur ein Bild geht hinaus und in den Zwischenspeicher. Bestimmt wird
        // am Inhalt, nicht an der Angabe von Plex.
        $typ = \App\Plex\PlexBild::bildtyp($antwort->body);

        if ($typ === null) {
            http_response_code(502);

            return '';
        }

        // Erst ablegen, dann ausliefern. Schlägt das Schreiben fehl — volle
        // Platte, fehlende Rechte —, geht das Bild trotzdem raus: ein
        // Zwischenspeicher darf nichts kaputt machen, was ohne ihn ginge.
        if (@mkdir(dirname($abgel), 0o775, true) || is_dir(dirname($abgel))) {
            @file_put_contents($abgel, $antwort->body);
        }

        \App\Plex\PlexBild::kopf($antwort->body, $bildpfad, $name, $typ);

        return $antwort->body;
    }

    // --- Hilfen ---------------------------------------------------------------

    private function pinStarten(string $rueckkehr, string $beiFehler): string
    {
        try {
            $pin = $this->tvClient()->pinAnfordern();
        } catch (\Throwable $fehler) {
            return $this->redirect($beiFehler . '?fehler=' . urlencode($fehler->getMessage()));
        }

        setcookie(self::PIN_COOKIE, (new PinSiegel($this->database))->keks((int) $pin['id']), [
            'expires'  => time() + 900,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            // Wie die Sitzung: ueber HTTPS geht der Keks nur ueber HTTPS mit.
            'secure'   => Anfrage::istGesichert(),
        ]);

        $adresse = $this->tvClient()->anmeldeAdresse($pin['code'], $this->vollstaendigeAdresse($rueckkehr));

        header('Location: ' . $adresse);

        return '';
    }

    /**
     * Fragt Plex, ob die Kennung eingelöst wurde.
     *
     * Der Benutzer kommt von Plex zurück, sobald er dort fertig ist; trotzdem
     * wird ein paar Mal nachgefragt, weil die Kennung mitunter einen Moment
     * braucht, bis sie auf der Gegenseite gültig ist.
     */
    private function pinEinloesen(): ?string
    {
        $pinId = (new PinSiegel($this->database))->nummer((string) ($_COOKIE[self::PIN_COOKIE] ?? ''));

        if ($pinId <= 0) {
            return null;
        }

        setcookie(self::PIN_COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);

        $client = $this->tvClient();

        for ($versuch = 0; $versuch < 5; $versuch++) {
            $merkmal = $client->pinEinloesen($pinId);

            if ($merkmal !== null) {
                return $merkmal;
            }

            usleep(600_000);
        }

        return null;
    }

    /**
     * Darf das Konto auf den Server? null, wenn plex.tv die Frage nicht
     * beantwortet hat. Das ist kein Nein: die Meldung soll dann nicht
     * behaupten, das Konto habe keinen Zugang.
     */
    private function hatZugang(PlexSettings $einstellungen, int $kontoId): ?bool
    {
        try {
            return $this->tvClient()->hatZugang($einstellungen->token, $einstellungen->machineId, $kontoId);
        } catch (\Throwable $fehler) {
            $this->logger()->warn('Zugangsprüfung bei Plex fehlgeschlagen: ' . $fehler->getMessage());

            return null;
        }
    }

    /** Hängt eine Zahl an, falls der Name schon vergeben ist. */
    private function freierName(string $wunsch): string
    {
        $basis = preg_replace('/[^A-Za-z0-9._-]/', '', $wunsch) ?: 'plex';
        $basis = substr($basis, 0, 56);
        $name  = $basis;

        for ($n = 2; $n < 100; $n++) {
            if ($this->database->scalar('SELECT id FROM app_user WHERE username = ?', [$name]) === null) {
                return $name;
            }

            $name = $basis . $n;
        }

        return $basis . bin2hex(random_bytes(3));
    }

    private function anmeldeFehler(string $meldung): string
    {
        return $this->twig()->render('login.twig', [
            'csrf_token' => $this->csrf->token(),
            'error'      => $meldung,
            'username'   => '',
            'theme'      => (new \App\Web\Preferences($this->database))->themeFromCookie(),
            'plex'       => PlexSettings::aus($this->config),
        ]);
    }

    private function vollstaendigeAdresse(string $pfad): string
    {
        return Anfrage::adresse($pfad, $this->urlBase);
    }

    private function ausFormular(): PlexSettings
    {
        return new PlexSettings(
            aktiv: true,
            host: $this->param('host'),
            port: (int) $this->param('port', '32400'),
            ssl: $this->param('ssl') !== '',
            urlBase: $this->param('url_base'),
            token: (string) $this->config->setting('plex_token', ''),
            machineId: (string) $this->config->setting('plex_machine_id', ''),
            bibliothekAktualisieren: true,
            anmeldung: false,
            watchlist: false,
            mapFrom: $this->param('map_from'),
            mapTo: $this->param('map_to'),
            clientId: (string) $this->config->setting('plex_client_id', ''),
        );
    }

    private function tvClient(): PlexTvClient
    {
        return new PlexTvClient($this->httpClient(), $this->clientId());
    }

    private function serverClient(PlexSettings $einstellungen): PlexServerClient
    {
        return new PlexServerClient($this->httpClient(), $einstellungen, $this->logger());
    }

    /**
     * Die Gerätekennung muss über die Zeit gleich bleiben, sonst erscheint
     * Foyer bei Plex nach jedem Aufruf als neues Gerät.
     */
    private function clientId(): string
    {
        $vorhanden = (string) $this->config->setting('plex_client_id', '');

        if ($vorhanden !== '') {
            return $vorhanden;
        }

        $neu = bin2hex(random_bytes(16));
        $this->config->saveSetting('plex_client_id', $neu);

        return $neu;
    }

    private function httpClient(): HttpClientInterface
    {
        return $this->http ?? new HttpClient();
    }

    private function logger(): Logger
    {
        return new Logger($this->database, 'plex');
    }
}
