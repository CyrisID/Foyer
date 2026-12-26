<?php

declare(strict_types=1);

namespace App\Setup;

use App\Core\Database;
use App\Core\Migrator;
use App\Core\Version;
use PDO;

/**
 * Der Installationsvorgang, getrennt von seiner Darstellung.
 *
 * Der Zustand wird nicht in einer Sitzung gehalten, sondern jedes Mal neu aus
 * der Umgebung abgeleitet: gibt es eine Konfiguration, steht das Schema, gibt
 * es einen Administrator. Damit übersteht ein abgebrochener Vorgang jeden
 * Neustart des Browsers, und es kann keinen Zustand geben, den die Anwendung
 * für erreicht hält, obwohl er es nicht ist.
 */
final class Installer
{
    public const STEP_REQUIREMENTS = 'requirements';
    public const STEP_DATABASE     = 'database';
    public const STEP_SCHEMA       = 'schema';
    public const STEP_ADMIN        = 'admin';
    public const STEP_MEDIA        = 'media';
    public const STEP_WORKER       = 'worker';
    public const STEP_DONE         = 'done';

    /** Die aelteste Fassung von MariaDB, mit der Foyer geprueft ist. */
    private const MARIADB_AB = '10.6';

    public function __construct(private readonly string $rootPath)
    {
    }

    /**
     * Kommt die Anfrage aus dem eigenen Netz?
     *
     * Solange var/installed.lock fehlt, nimmt die Einrichtung jede Eingabe an,
     * ohne Anmeldung. Das ist bei der ersten Einrichtung so gewollt, wird
     * aber zur offenen Tuer, sobald jemand die Sperre loescht, um den
     * Assistenten erneut zu benutzen, und Foyer von aussen erreichbar ist:
     * dann liessen sich Administratoren anlegen und Zugangsdaten
     * ueberschreiben. Steht schon eine Konfiguration, gilt deshalb diese
     * Pruefung.
     *
     * Als eigenes Netz zaehlen Loopback, die privaten IPv4-Bereiche,
     * link-lokale Adressen, IPv6-ULA und 100.64.0.0/10 (Carrier-Grade-NAT,
     * darin auch Tailscale). Dazu jede IPv6-Adresse im selben /64 wie der
     * Server: eine Fritz!Box verteilt im Heimnetz oft globale IPv6-Adressen,
     * und der Rechner am Schreibtisch kaeme sonst nicht durch.
     *
     * Steht ein Reverse-Proxy auf demselben Rechner davor, kommt jede Anfrage
     * als Loopback an. Geprueft werden deshalb die Adressen, die der Proxy
     * weiterreicht, und jede muss passen (Anfrage::absenderAdressen); bis
     * 0.8.12 galt hinter so einem Proxy jede Anfrage als eigenes Netz.
     */
    public static function ausDemHeimnetz(string $client, string $server = ''): bool
    {
        // Den Zonenindex einer link-lokalen Adresse («fe80::1%11») abtrennen:
        // so liefert sie Windows, und als gueltige Adresse gilt sie damit nicht.
        $client = (string) preg_replace('/%[0-9A-Za-z._-]+$/', '', trim($client));
        $server = (string) preg_replace('/%[0-9A-Za-z._-]+$/', '', trim($server));

        // IPv4 in IPv6-Schreibweise («::ffff:192.168.1.5») wie IPv4 behandeln.
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $client, $treffer) === 1) {
            $client = $treffer[1];
        }

        if (filter_var($client, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Privat oder reserviert: 10/8, 172.16/12, 192.168/16, 127/8,
        // 169.254/16, ::1, fe80::/10, fc00::/7.
        if (filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }

        // 100.64.0.0/10
        if (filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && (ip2long($client) & 0xFFC00000) === 0x64400000
        ) {
            return true;
        }

        $a = @inet_pton($client);
        $b = $server === '' ? false : @inet_pton($server);

        return $a !== false && $b !== false && strlen($a) === 16 && strlen($b) === 16
            && substr($a, 0, 8) === substr($b, 0, 8);
    }

    public function isInstalled(): bool
    {
        return is_file($this->lockPath());
    }

    /** Welcher Schritt als nächstes ansteht. */
    public function currentStep(): string
    {
        if ($this->isInstalled()) {
            return self::STEP_DONE;
        }

        if (!is_file($this->configPath())) {
            return self::STEP_DATABASE;
        }

        try {
            $database = $this->database();
        } catch (\Throwable) {
            // Konfiguration da, Verbindung aber nicht nutzbar: zurück zum Formular.
            return self::STEP_DATABASE;
        }

        $migrator = new Migrator($database, $this->rootPath . '/db/migrations');

        if ($migrator->pending() !== []) {
            return self::STEP_SCHEMA;
        }

        $admins = (int) $database->scalar('SELECT COUNT(*) FROM app_user WHERE role = ?', ['admin']);

        if ($admins === 0) {
            return self::STEP_ADMIN;
        }

        // Nach dem Konto kommen zwei Schritte, die sich ueberspringen lassen.
        // Ohne Wurzelordner findet Foyer nichts, deshalb steht er zuerst.
        if ((int) $database->scalar('SELECT COUNT(*) FROM root_folder') === 0) {
            return self::STEP_MEDIA;
        }

        return self::STEP_WORKER;
    }

    /**
     * Welcher Schritt zu einem Aufruf gehört.
     *
     * Zurückgehen darf man immer, vorgreifen nicht: ohne Konfiguration endete
     * «?step=media» sonst in einer leeren Seite, und jeder unbekannte Name
     * zeigte «Fertig», obwohl nichts eingerichtet war. Ordner und Dienst
     * lassen sich überspringen, ab dem Konto sind deshalb beide offen.
     */
    public function erlaubterSchritt(string $gewuenscht): string
    {
        $folge    = [self::STEP_REQUIREMENTS, self::STEP_DATABASE, self::STEP_SCHEMA,
            self::STEP_ADMIN, self::STEP_MEDIA, self::STEP_WORKER];
        $erreicht = $this->currentStep();
        $grenze   = $erreicht === self::STEP_MEDIA ? self::STEP_WORKER : $erreicht;
        $platz    = array_search($gewuenscht, $folge, true);

        return $platz !== false && $platz <= (int) array_search($grenze, $folge, true) ? $gewuenscht : $erreicht;
    }

    /**
     * Was in config.php steht. Leer, solange es keine gibt oder sie unlesbar ist.
     *
     * @return array<string, mixed>
     */
    public function konfiguration(): array
    {
        if (!is_file($this->configPath())) {
            return [];
        }

        $inhalt = @include $this->configPath();

        return is_array($inhalt) ? $inhalt : [];
    }

    /** Warum die gespeicherte Verbindung nicht trägt; null, wenn sie trägt oder es keine gibt. */
    public function verbindungsfehler(): ?string
    {
        if (!is_file($this->configPath())) {
            return null;
        }

        try {
            $this->database();
        } catch (\PDOException $fehler) {
            return $this->explainConnectionError($fehler);
        } catch (\Throwable $fehler) {
            return $fehler->getMessage();
        }

        return null;
    }

    /** Der Name der Instanz: aus der Datenbank, sonst aus der Konfiguration. */
    public function instanzname(): string
    {
        try {
            $name = $this->database()->scalar('SELECT value FROM config WHERE name = ?', ['instance_name']);
        } catch (\Throwable) {
            $name = null;
        }

        return trim((string) ($name ?? $this->konfiguration()['app']['name'] ?? '')) ?: Version::DEFAULT_NAME;
    }

    /**
     * Taugt dieser Datenbankserver?
     *
     * Die Migrationen benutzen «ADD COLUMN IF NOT EXISTS» und Verwandte, und
     * das kennt nur MariaDB. Bis 0.8.49 kam MySQL 8 hier durch und blieb
     * mitten im Schema stehen.
     */
    public static function versionTaugt(string $version): bool
    {
        // Manche Fassungen stellen ihrer Nummer aus alter Rücksicht «5.5.5-» voran.
        $version = (string) preg_replace('/^5\.5\.5-/', '', $version);

        return stripos($version, 'mariadb') !== false
            && preg_match('/^\d+\.\d+/', $version, $treffer) === 1
            && version_compare($treffer[0], self::MARIADB_AB, '>=');
    }

    /**
     * Prüft die Zugangsdaten, bevor irgendetwas geschrieben wird.
     *
     * @param array{host:string,port:int,name:string,user:string,password:string} $settings
     */
    public function testConnection(array $settings): void
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $settings['host'], $settings['port']);

        try {
            $pdo = new PDO($dsn, $settings['user'], $settings['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (\PDOException $error) {
            throw new \RuntimeException($this->explainConnectionError($error));
        }

        $version = (string) self::wert($pdo, 'SELECT VERSION()');

        if (!self::versionTaugt($version)) {
            throw new \RuntimeException(
                "Der Server meldet Version $version. Foyer braucht MariaDB " . self::MARIADB_AB
                . ' oder neuer; MySQL und ältere Fassungen von MariaDB reichen nicht.'
            );
        }

        $name    = $settings['name'];
        $sqlName = preg_match('/^\w+$/', $name) === 1 ? $name : '`' . str_replace('`', '``', $name) . '`';
        $rechte  = "GRANT ALL PRIVILEGES ON $sqlName.* TO " . $this->sqlKonto($pdo) . ';';

        $exists = self::wert(
            $pdo,
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $pdo->quote($name)
        );

        // Eine Datenbank ohne Rechte daran zeigt der Server gar nicht erst.
        // Beides nennen: «gibt es nicht» schickte den in die Irre, der sie
        // angelegt und nur die Rechte vergessen hat.
        if ($exists === false) {
            throw new \RuntimeException(
                "Die Datenbank «{$name}» ist für den Benutzer «{$settings['user']}» nicht zu sehen. Entweder "
                . "gibt es sie noch nicht, oder ihm fehlen die Rechte daran. Als Administrator der Datenbank:\n"
                . "CREATE DATABASE IF NOT EXISTS $sqlName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
                . $rechte
            );
        }

        // Rechte tatsächlich ausprobieren statt GRANT-Tabellen zu deuten, und
        // zwar alle, die Schema und Betrieb brauchen: fehlte eines, bräche
        // eine Migration mittendrin ab.
        try {
            foreach ([
                'USE `' . str_replace('`', '``', $name) . '`',
                'DROP TABLE IF EXISTS _install_probe',
                'CREATE TABLE _install_probe (id INT PRIMARY KEY, eltern INT) ENGINE=InnoDB',
                'ALTER TABLE _install_probe ADD COLUMN wert INT, ADD INDEX (wert), '
                    . 'ADD FOREIGN KEY (eltern) REFERENCES _install_probe (id)',
                'INSERT INTO _install_probe (id, wert) VALUES (1, 1)',
                'UPDATE _install_probe SET wert = 2',
                'DELETE FROM _install_probe',
                'DROP TABLE _install_probe',
            ] as $anweisung) {
                $pdo->exec($anweisung);
            }
        } catch (\PDOException $error) {
            throw new \RuntimeException(
                "Dem Benutzer «{$settings['user']}» fehlen Rechte an der Datenbank «{$name}». "
                . "Als Administrator der Datenbank:\n$rechte\nMeldung des Servers: " . $error->getMessage()
            );
        }

        $this->pruefeEigeneDatenbank($pdo, $name);
    }

    /** Der erste Wert einer Abfrage; false, wenn sie nichts liefert. */
    private static function wert(PDO $pdo, string $sql): mixed
    {
        $ergebnis = $pdo->query($sql);

        return $ergebnis === false ? false : $ergebnis->fetchColumn();
    }

    /** Das Konto, unter dem der Server die Verbindung führt, in der Schreibweise für GRANT. */
    private function sqlKonto(PDO $pdo): string
    {
        $konto = (string) self::wert($pdo, 'SELECT CURRENT_USER()');
        $trenn = (int) strrpos($konto, '@');

        return $pdo->quote(substr($konto, 0, $trenn)) . '@' . $pdo->quote(substr($konto, $trenn + 1));
    }

    /**
     * Foyer braucht eine Datenbank für sich.
     *
     * Bis 0.8.49 legte die Einrichtung ihre Tabellen neben fremde. Hiess eine
     * davon wie eine von Foyer, blieb das Schema stehen, genauso wie nach
     * einer abgebrochenen Einrichtung, und die Meldung nannte nur den
     * SQL-Fehler.
     */
    private function pruefeEigeneDatenbank(PDO $pdo, string $name): void
    {
        $tabellen = (int) self::wert(
            $pdo,
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($name)
        );

        if ($tabellen === 0) {
            return;
        }

        try {
            $stand = self::wert($pdo, "SELECT value FROM config WHERE name = 'schema_version'");
        } catch (\PDOException) {
            $stand = false;
        }

        if ($stand !== false && $stand !== null) {
            return;
        }

        throw new \RuntimeException(
            "In der Datenbank «{$name}» liegen schon Tabellen, aber kein vollständiges Foyer. Foyer braucht eine "
            . 'eigene, leere Datenbank: trag eine andere ein. Stammen die Tabellen von einer abgebrochenen '
            . 'Einrichtung, lösche die Datenbank und lege sie neu an.'
        );
    }

    /**
     * «foyer», «/foyer/» und «https://server/foyer» meinen dasselbe: «/foyer».
     *
     * Ohne den Schrägstrich davor führte nach der Einrichtung jeder Verweis
     * ins Leere.
     */
    public static function unterverzeichnis(string $eingabe): string
    {
        $eingabe = (string) preg_replace('#^https?://[^/]*#i', '', trim($eingabe));
        $eingabe = trim(str_replace('\\', '/', $eingabe), '/ ');

        return $eingabe === '' ? '' : '/' . $eingabe;
    }

    /** @param array{host:string,port:int,name:string,user:string,password:string} $db */
    public function writeConfig(array $db, string $timezone, string $urlBase, string $instanceName): void
    {
        $template = file_get_contents($this->rootPath . '/config/config.php.dist');

        if ($template === false) {
            throw new \RuntimeException('config/config.php.dist wurde nicht gefunden.');
        }

        // Eine unbekannte Zeitzone fiele erst im Betrieb auf: PHP rechnete dann
        // still in UTC, und jede Uhrzeit wiche ab.
        if (!@date_default_timezone_set($timezone)) {
            throw new \RuntimeException("Die Zeitzone «{$timezone}» kennt PHP nicht. Üblich ist Europe/Berlin.");
        }

        $config = [
            'db'  => $db,
            'app' => [
                'name'     => $instanceName,
                'url_base' => self::unterverzeichnis($urlBase),
                'timezone' => $timezone,
                'locale'   => 'de',
                'debug'    => false,
            ],
            // Den tatsaechlich gefundenen Pfad eintragen, nicht einen
            // zusammengesetzten: sonst steht in der Konfiguration ein Pfad, an
            // dem nichts liegt, und niemand merkt es.
            'paths'  => ['ffprobe' => (new \App\Media\Ffprobe($this->rootPath))->pfad() ?? ''],
            'worker' => ['tick_seconds' => 5, 'max_runtime_hours' => 24],
        ];

        $written = file_put_contents(
            $this->configPath(),
            "<?php\n\n// Von der Einrichtung erzeugt am " . date('d.m.Y H:i') . ".\n"
            . "return " . var_export($config, true) . ";\n"
        );

        if ($written === false) {
            throw new \RuntimeException('config/config.php konnte nicht geschrieben werden. Fehlt das Schreibrecht?');
        }

        // Sonst liest die naechste Anfrage noch die alte Fassung aus dem
        // Zwischenspeicher, mit den Zugangsdaten von vorhin.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($this->configPath(), true);
        }
    }

    /**
     * @param callable(string):void|null $report
     * @return list<string>
     */
    public function runMigrations(?callable $report = null): array
    {
        // Unter Windows misst PHP die Laufzeit nach der Uhr. Auf einer
        // langsamen Platte reichten die ueblichen dreissig Sekunden nicht, und
        // ein Abbruch mittendrin laesst sich nicht wiederholen.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);

        $database = $this->database();
        $migrator = new Migrator($database, $this->rootPath . '/db/migrations');
        $erstmals = $migrator->currentVersion() === 0;

        if ($erstmals) {
            $this->pruefeEigeneDatenbank($database->pdo(), (string) ($this->konfiguration()['db']['name'] ?? ''));
        }

        $applied = $migrator->migrate($report);

        // Ohne diesen Eintrag hielte die Systemseite eine frische Installation
        // fuer veraltet, weil sie keine Programmversion vorfaende.
        $database->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['app_version', Version::APP]
        );

        // Der Name stammt aus dem Schritt Datenbank, da gab es die Tabelle
        // dafuer noch nicht. Spaeter gilt, was in den Einstellungen steht.
        if ($erstmals) {
            $this->saveInstanceName(trim((string) ($this->konfiguration()['app']['name'] ?? '')));
        }

        return $applied;
    }

    /** Anzeigename der Instanz. Steht in der Datenbank, damit er jederzeit änderbar bleibt. */
    public function saveInstanceName(string $name): void
    {
        $this->database()->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['instance_name', $name === '' ? Version::DEFAULT_NAME : $name]
        );
    }

    public function createAdmin(string $username, string $password, string $displayName): void
    {
        // Der Schritt legt das erste Konto an, nicht weitere. Nach geloeschter
        // Sperre nahm er bisher jedes Formular an und legte Administratoren
        // dazu, ohne zu fragen, wer da kommt.
        if ((int) $this->database()->scalar('SELECT COUNT(*) FROM app_user WHERE role = ?', ['admin']) > 0) {
            throw new \RuntimeException('Es gibt schon ein Administratorkonto. Weitere legst du in Foyer '
                . 'unter Einstellungen, Benutzer an.');
        }

        if (strlen($password) < 10) {
            throw new \RuntimeException('Das Kennwort braucht mindestens zehn Zeichen.');
        }

        if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            throw new \RuntimeException('Der Benutzername braucht 3 bis 64 Zeichen: Buchstaben ohne Umlaute, '
                . 'Ziffern, Punkt, Strich und Unterstrich. Der Anzeigename darf alles enthalten.');
        }

        $this->database()->insert('app_user', [
            'username'      => $username,
            'display_name'  => $displayName !== '' ? $displayName : $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role'          => 'admin',
            'auto_approve'  => 1,
        ]);
    }

    /**
     * Sperrt die Einrichtung ab. Ohne diese Datei bliebe install.php für jeden
     * erreichbar, der die Adresse kennt.
     */
    public function finish(): void
    {
        $pfad = $this->lockPath();

        // Nicht stillschweigend scheitern lassen. Ohne die Sperrdatei gilt die
        // Installation als unfertig: die Anwendung leitet weiter zum Installer,
        // und der bleibt fuer jeden erreichbar, der die Adresse kennt. Das ist
        // zu wichtig, um es einer PHP-Warnung im Serverprotokoll zu ueberlassen.
        if (@file_put_contents($pfad, date('c') . "\n") === false) {
            $ordner = dirname($pfad);

            throw new \RuntimeException(
                "Die Sperrdatei $pfad liess sich nicht anlegen. Der Benutzer, unter dem der "
                . "Anwendungspool laeuft, braucht Schreibrecht auf $ordner. Unter Windows genuegt "
                . 'dafuer meist: icacls "' . str_replace('/', '\\', $ordner)
                . '" /grant "IIS_IUSRS:(OI)(CI)M" /T'
            );
        }
    }

    /**
     * Legt den ersten Wurzelordner an. Ohne ihn findet der Scan nichts und der
     * Import weiss nicht wohin, deshalb fragt der Installer danach.
     */
    public function addRootFolder(string $pfad, string $art): void
    {
        $pfad = rtrim(trim($pfad), '/\\');

        if ($pfad === '') {
            throw new \RuntimeException('Der Pfad fehlt.');
        }

        if (!is_dir($pfad)) {
            throw new \RuntimeException("Den Ordner $pfad gibt es nicht oder er ist von hier aus nicht erreichbar.");
        }

        // Durch Schreiben, nicht mit is_writable(): das sieht unter Windows
        // die NTFS-Rechte nicht (siehe Requirements::schreibprobe).
        if (($grund = Requirements::schreibprobe($pfad)) !== null) {
            throw new \RuntimeException(
                "In $pfad darf nicht geschrieben werden ($grund). Der Anwendungspool braucht dort Schreibrecht, "
                . 'sonst lässt sich nichts importieren.'
            );
        }

        $this->database()->execute(
            'INSERT IGNORE INTO root_folder (path, media_type) VALUES (?, ?)',
            [$pfad, in_array($art, ['movie', 'series', 'both'], true) ? $art : 'both']
        );
    }

    /** Waehrend der Einrichtung darf ein versehentlich angelegter Ordner wieder weg. */
    public function removeRootFolder(int $id): void
    {
        $this->database()->execute('DELETE FROM root_folder WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function rootFolders(): array
    {
        return $this->database()->all('SELECT * FROM root_folder ORDER BY id');
    }

    /**
     * Legt die Metadatenquelle und ihren Schluessel fest.
     *
     * Beides gilt zunaechst fuer Filme wie fuer Serien; wer sie trennen will,
     * macht das spaeter in den Einstellungen.
     */
    public function saveMetadataProvider(string $quelle, string $schluessel): void
    {
        $quelle = isset(\App\Metadata\MetadataFactory::QUELLEN[$quelle]) ? $quelle : 'omdb';
        $datenbank = $this->database();

        foreach (['metadata_provider_movie' => $quelle, 'metadata_provider_series' => $quelle] as $name => $wert) {
            $datenbank->execute(
                'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
                [$name, $wert]
            );
        }

        if (trim($schluessel) === '') {
            return;
        }

        $datenbank->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$quelle . '_api_key', trim($schluessel)]
        );
    }

    /**
     * Dolby Vision 5 umwandeln, an oder aus. Ob der Fernseher Dolby Vision
     * kann, weiss nur der Betreiber; gefragt wird deshalb hier, im Schritt
     * Medien. Spaeter unter Einstellungen, Umwandlung.
     */
    public function saveUmwandlung(bool $an): void
    {
        $this->database()->execute(
            'INSERT INTO config (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [\App\Media\Umwandlung::SCHALTER, $an ? '1' : '0']
        );
    }

    public function umwandlungAn(): bool
    {
        return $this->database()->scalar(
            'SELECT value FROM config WHERE name = ?',
            [\App\Media\Umwandlung::SCHALTER]
        ) === '1';
    }

    public function database(): Database
    {
        $zugang = $this->konfiguration()['db'] ?? null;

        if (!is_array($zugang)) {
            throw new \RuntimeException('In config/config.php stehen keine Zugangsdaten zur Datenbank.');
        }

        return new Database($zugang);
    }

    private function explainConnectionError(\PDOException $error): string
    {
        $message = $error->getMessage();

        return match (true) {
            str_contains($message, '1045') => 'Benutzername oder Kennwort wurden abgelehnt.',
            str_contains($message, '2002') => 'Der Server ist unter dieser Adresse nicht erreichbar. Läuft MariaDB?',
            str_contains($message, '1049') => 'Diese Datenbank gibt es auf dem Server nicht.',
            str_contains($message, '1044') => 'Der Benutzer darf nicht auf diese Datenbank zugreifen.',
            default                        => 'Verbindung fehlgeschlagen: ' . $message,
        };
    }

    private function configPath(): string
    {
        return $this->rootPath . '/config/config.php';
    }

    private function lockPath(): string
    {
        return $this->rootPath . '/var/installed.lock';
    }
}
