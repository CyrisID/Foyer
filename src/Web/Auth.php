<?php

declare(strict_types=1);

namespace App\Web;

use App\Core\Database;

/**
 * Anmeldung, Sitzung und Rollen.
 *
 * Die Sitzung liegt in der Tabelle app_session, nicht in einer PHP-Sitzung.
 * Das hat unter IIS einen praktischen Vorteil: der Anwendungspool darf jederzeit
 * durchstarten, ohne dass jemand ausgeloggt wird, und eine Sitzung laesst sich
 * von aussen beenden, indem man die Zeile loescht.
 *
 * In der Tabelle steht nicht der Wert aus dem Keks, sondern sein Pruefwert
 * (siehe pruefwert()). Bis 0.8.19 stand dort der Keks selbst: wer die Datenbank
 * oder eine Sicherung aus var/backup lesen konnte, war damit dreissig Tage lang
 * ohne Kennwort angemeldet. Aus dem Pruefwert laesst sich der Keks nicht
 * zurueckrechnen, und als Keks vorgelegt passt er nicht.
 */
final class Auth
{
    private const COOKIE   = 'foyer_session';
    private const GERAET   = 'foyer_geraet';
    private const LIFETIME = 30 * 24 * 3600;

    /** Hoehere Zahl bedeutet mehr Rechte. */
    private const RANK = ['requester' => 1, 'manager' => 2, 'admin' => 3];

    /** @var array<string, mixed>|null|false false = noch nicht nachgesehen */
    private array|null|false $user = false;

    /** Wie die laufende Sitzung in app_session steht, sobald user() sie gefunden hat. */
    private ?string $ablage = null;

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Prueft Zugangsdaten und legt bei Erfolg eine Sitzung an.
     *
     * @return array<string, mixed>|null
     */
    public function attempt(string $username, string $password): ?array
    {
        $user = $this->database->one(
            'SELECT * FROM app_user WHERE username = ?',
            [$username]
        );

        // Auch ohne Treffer einen Hash pruefen, damit die Antwortzeit nicht
        // verraet, ob es den Benutzernamen gibt.
        $hash = $user['password_hash'] ?? '$2y$12$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidinv';

        if (!password_verify($password, (string) $hash) || $user === null) {
            return null;
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->database->update(
                'app_user',
                ['password_hash' => password_hash($password, PASSWORD_DEFAULT)],
                'id = ?',
                [$user['id']]
            );
        }

        $this->database->update('app_user', ['last_login' => date('Y-m-d H:i:s')], 'id = ?', [$user['id']]);
        $this->startSession((int) $user['id']);

        $this->user = $user;

        return $user;
    }

    /**
     * Was von einem Sitzungskeks in app_session steht: SHA-256, Base64-kodiert.
     *
     * Base64 statt Hex, damit sich der Pruefwert (44 Zeichen) vom Keks
     * (64 Hexziffern) unterscheiden laesst. Migration 041 und der Uebergang in
     * user() verlassen sich darauf.
     */
    public static function pruefwert(string $merkmal): string
    {
        return base64_encode(hash('sha256', $merkmal, true));
    }

    /**
     * @param string|null $geraet Name eines gekoppelten Geraets, etwa eines
     *        Fernsehers. Dessen Sitzung bleibt, solange sie benutzt wird.
     */
    public function startSession(int $userId, ?string $geraet = null): string
    {
        $token = bin2hex(random_bytes(32));

        // Die Spalten fuer Geraete gibt es erst ab Schema 42. Eine gewoehnliche
        // Anmeldung nennt sie nicht, damit sie auch zwischen Paket und
        // Nachziehen der Datenbank gelingt.
        $this->database->insert('app_session', [
            'token'      => self::pruefwert($token),
            'user_id'    => $userId,
            'expires_at' => date('Y-m-d H:i:s', time() + self::LIFETIME),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ...($geraet === null ? [] : ['geraet' => mb_substr($geraet, 0, 64), 'zuletzt' => date('Y-m-d H:i:s')]),
        ]);

        $this->kekse($token, $geraet !== null);
        $this->ablage = self::pruefwert($token);

        return $token;
    }

    /**
     * Setzt den Sitzungskeks, bei einem Geraet dazu einen Hinweis.
     *
     * Der Hinweis «foyer_geraet» spart allen anderen Anfragen die Frage, ob
     * die Sitzung nachgeschoben werden muss. Entscheiden tut er nichts: was
     * ein Geraet ist, steht in der Tabelle.
     */
    private function kekse(string $token, bool $geraet): void
    {
        $merkmale = [
            'expires'  => time() + self::LIFETIME,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => Anfrage::istGesichert(),
        ];

        setcookie(self::COOKIE, $token, $merkmale);

        if ($geraet) {
            setcookie(self::GERAET, '1', $merkmale);
        }
    }

    /**
     * Eine gekoppelte Sitzung laeuft nicht ab, solange sie benutzt wird.
     *
     * Hoechstens einmal je Stunde wird nachgeschoben, auf dreissig Tage ab
     * jetzt; mit ihr der Keks. Ein Fernseher, der einen Monat aus bleibt,
     * muss neu gekoppelt werden.
     */
    private function geraetNachschieben(string $token, string $pruefwert): void
    {
        $geaendert = $this->database->execute(
            'UPDATE app_session SET zuletzt = NOW(), expires_at = ?
              WHERE token = ? AND geraet IS NOT NULL
                AND (zuletzt IS NULL OR zuletzt < NOW() - INTERVAL 1 HOUR)',
            [date('Y-m-d H:i:s', time() + self::LIFETIME), $pruefwert]
        )->rowCount();

        if ($geaendert > 0) {
            $this->kekse($token, true);
        }
    }

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        if ($this->user !== false) {
            return $this->user;
        }

        $token = (string) ($_COOKIE[self::COOKIE] ?? '');

        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return $this->user = null;
        }

        $sql = 'SELECT u.* FROM app_session s JOIN app_user u ON u.id = s.user_id
                 WHERE s.token = ? AND s.expires_at > NOW()';

        $pruefwert = self::pruefwert($token);
        $row       = $this->database->one($sql, [$pruefwert]);

        if ($row !== null) {
            $this->ablage = $pruefwert;

            if (isset($_COOKIE[self::GERAET])) {
                $this->geraetNachschieben($token, $pruefwert);
            }

            return $this->user = $row;
        }

        // Uebergang: eine Sitzung von vor 0.8.20, in der noch der Keks selbst
        // steht. Das Update laeuft in zwei Anfragen, Paket einspielen und
        // Datenbank nachziehen, und die zweite laeuft schon mit diesem Code.
        // Ohne den Uebergang stuende der Administrator dort vor der
        // Anmeldeseite und das Nachziehen bliebe liegen. Migration 041 loescht
        // alle alten Sitzungen; danach findet diese Abfrage nichts mehr.
        // Ein Pruefwert aus einer Sicherung kommt hier nicht durch: er hat
        // 44 Zeichen, und als Keks gilt nur, was 64 Hexziffern hat.
        $row = $this->database->one($sql, [$token]);

        if ($row !== null) {
            $this->ablage = $token;
        }

        return $this->user = $row;
    }

    public function logout(): void
    {
        $token = (string) ($_COOKIE[self::COOKIE] ?? '');

        if ($token !== '') {
            $this->database->execute(
                'DELETE FROM app_session WHERE token = ?',
                [$this->sitzungsmerkmal() ?? self::pruefwert($token)]
            );
        }

        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/']);
        setcookie(self::GERAET, '', ['expires' => time() - 3600, 'path' => '/']);
        $this->user   = null;
        $this->ablage = null;
    }

    /**
     * Die laufende Sitzung, wie sie in app_session steht, oder null.
     *
     * Gebraucht, um beim Kennwortwechsel alle *anderen* Sitzungen zu beenden,
     * ohne sich selbst hinauszuwerfen. Das ist der Pruefwert, nicht der Keks;
     * der stuende in keiner Zeile.
     */
    public function sitzungsmerkmal(): ?string
    {
        $this->user();

        return $this->ablage;
    }

    public function isLoggedIn(): bool
    {
        return $this->user() !== null;
    }

    public function hasRole(string $minimum): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return (self::RANK[(string) $user['role']] ?? 0) >= (self::RANK[$minimum] ?? 99);
    }

    /** Raeumt abgelaufene Sitzungen weg. Wird gelegentlich beim Anmelden aufgerufen. */
    public function pruneSessions(): void
    {
        $this->database->execute('DELETE FROM app_session WHERE expires_at < NOW()');
    }
}
