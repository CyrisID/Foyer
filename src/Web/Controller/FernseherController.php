<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Logger;
use App\Web\Anfrage;
use App\Web\Auth;

/**
 * Der Fernseher: Einstieg, Kopplung per Code und die Liste gekoppelter Geraete.
 *
 * Die App auf dem Fernseher oeffnet /login/tv. Das schaltet die Ansicht fuer
 * die Fernbedienung ein und zeigt, solange niemand angemeldet ist, einen
 * Code. Ein angemeldeter Benutzer bestaetigt ihn unter Einstellungen ->
 * Fernseher; danach meldet der Fernseher sich mit dessen Konto an. Ein
 * Kennwort mit der Fernbedienung einzutippen entfaellt damit, und das
 * Kennwort kommt nie auf den Fernseher.
 *
 * Erraten laesst sich ein Code praktisch nicht: sechs Zeichen aus 25 sind
 * rund 244 Millionen Moeglichkeiten, ein Code gilt zehn Minuten, und
 * bestaetigen kann nur, wer schon angemeldet ist.
 */
final class FernseherController extends AbstractController
{
    /** Der Keks, mit dem der Fernseher seine Kopplung wiedererkennt. */
    private const KEKS = 'foyer_kopplung';

    /** So lange gilt ein Code, in Sekunden. */
    public const GUELTIG = 600;

    /** Ohne 0/O, 1/I/L, 2/Z, 5/S, 8/B: nichts, was man am Fernseher verwechselt. */
    private const ZEICHEN = 'ACDEFGHJKMNPQRTUVWXY34679';

    // --- Am Fernseher ---------------------------------------------------------

    /** Der Einstieg der App. */
    public function start(): string
    {
        // Ein Browser am Rechner oder Telefon wird hier nicht zum Fernseher.
        // Wer angemeldet ist, kommt dorthin, wo ein Code bestaetigt wird.
        if (!Anfrage::vomFernseher()) {
            return $this->redirect($this->auth->isLoggedIn() ? '/einstellungen/fernseher' : '/login');
        }

        setcookie(Anfrage::ANSICHT, 'tv', [
            'expires'  => time() + 365 * 24 * 3600,
            'path'     => '/',
            'samesite' => 'Lax',
            'secure'   => Anfrage::istGesichert(),
        ]);
        $_COOKIE[Anfrage::ANSICHT] = 'tv';

        if ($this->auth->isLoggedIn()) {
            return $this->redirect('/');
        }

        $kopplung = $this->ausKeks() ?? $this->neu();

        return $this->twig()->render('tv/kopplung.twig', [
            'code'    => substr($kopplung['code'], 0, 3) . '-' . substr($kopplung['code'], 3),
            'adresse' => preg_replace('#^https?://#', '', Anfrage::adresse('/koppeln', $this->urlBase)),
            'gueltig' => self::GUELTIG,
        ]);
    }

    /** Fragt der Fernseher alle zwei Sekunden: ist der Code bestaetigt? */
    public function stand(): string
    {
        $kopplung = $this->ausKeks();

        if ($kopplung === null) {
            return $this->json(['status' => 'abgelaufen']);
        }

        if ($kopplung['user_id'] === null) {
            return $this->json(['status' => 'wartet']);
        }

        // Erst loeschen, dann anmelden: zwei Abfragen kurz hintereinander
        // sollen nicht zwei Sitzungen anlegen.
        $geloescht = $this->database->execute(
            'DELETE FROM tv_kopplung WHERE merkmal = ? AND user_id IS NOT NULL',
            [$kopplung['merkmal']]
        )->rowCount();

        if ($geloescht === 0) {
            return $this->json(['status' => 'abgelaufen']);
        }

        setcookie(self::KEKS, '', ['expires' => time() - 3600, 'path' => '/']);
        $this->auth->startSession((int) $kopplung['user_id'], (string) ($kopplung['geraet'] ?: 'Fernseher'));

        $this->logger()->info(sprintf(
            '%s für Benutzer %d gekoppelt.',
            (string) ($kopplung['geraet'] ?: 'Fernseher'),
            (int) $kopplung['user_id']
        ));

        return $this->json(['status' => 'gekoppelt']);
    }

    // --- In den Einstellungen -------------------------------------------------

    /** Code bestaetigen und gekoppelte Fernseher verwalten. */
    public function seite(): string
    {
        $admin = $this->auth->hasRole('admin');

        // Jeder sieht seine eigenen Fernseher, der Administrator alle.
        return $this->render('settings/fernseher.twig', [
            'nav'     => 'settings',
            'bereich' => 'fernseher',
            'geraete' => $this->database->all(
                'SELECT LEFT(SHA2(s.token, 256), 16) AS kennung, s.geraet, s.created_at, s.zuletzt,
                        s.expires_at, u.display_name, u.username
                   FROM app_session s JOIN app_user u ON u.id = s.user_id
                  WHERE s.geraet IS NOT NULL AND s.expires_at > NOW() AND (? OR s.user_id = ?)
               ORDER BY s.created_at DESC',
                [$admin ? 1 : 0, $this->benutzerId()]
            ),
            'alle'    => $admin,
            'ok'      => $this->param('ok'),
            'fehler'  => $this->param('fehler'),
            'code'    => $this->param('code'),
        ]);
    }

    public function bestaetigen(): string
    {
        $this->requireCsrf();

        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $this->param('code')));

        if (strlen($code) !== 6) {
            return $this->redirect('/einstellungen/fernseher?fehler=form');
        }

        $geaendert = $this->database->execute(
            'UPDATE tv_kopplung SET user_id = ?
              WHERE code = ? AND user_id IS NULL AND angelegt > NOW() - INTERVAL ? SECOND',
            [$this->benutzerId(), $code, self::GUELTIG]
        )->rowCount();

        if ($geaendert === 0) {
            $this->logger()->warn(sprintf(
                'Kopplung: «%s» von Benutzer %d passte zu keinem offenen Code.',
                $code,
                $this->benutzerId()
            ));

            return $this->redirect('/einstellungen/fernseher?fehler=unbekannt');
        }

        return $this->redirect('/einstellungen/fernseher?ok=gekoppelt');
    }

    public function trennen(): string
    {
        $this->requireCsrf();

        $kennung = $this->param('geraet');

        if (preg_match('/^[0-9a-f]{16}$/', $kennung) !== 1) {
            return $this->redirect('/einstellungen/fernseher?fehler=form');
        }

        // Jeder trennt seine eigenen, der Administrator jedes.
        $this->database->execute(
            'DELETE FROM app_session
              WHERE geraet IS NOT NULL AND LEFT(SHA2(token, 256), 16) = ? AND (? OR user_id = ?)',
            [$kennung, $this->auth->hasRole('admin') ? 1 : 0, $this->benutzerId()]
        );

        return $this->redirect('/einstellungen/fernseher?ok=getrennt');
    }

    /** Die kurze Adresse, die der Fernseher nennt. */
    public function koppeln(): string
    {
        return $this->redirect('/einstellungen/fernseher');
    }

    // --- Hilfen ---------------------------------------------------------------

    /**
     * Die offene Kopplung dieses Fernsehers, solange ihr Code gilt.
     *
     * @return array{merkmal: string, code: string, user_id: ?int, geraet: ?string}|null
     */
    private function ausKeks(): ?array
    {
        $keks = (string) ($_COOKIE[self::KEKS] ?? '');

        if (strlen($keks) !== 64 || !ctype_xdigit($keks)) {
            return null;
        }

        $zeile = $this->database->one(
            'SELECT merkmal, code, user_id, geraet FROM tv_kopplung
              WHERE merkmal = ? AND angelegt > NOW() - INTERVAL ? SECOND',
            [Auth::pruefwert($keks), self::GUELTIG]
        );

        return $zeile === null ? null : [
            'merkmal' => (string) $zeile['merkmal'],
            'code'    => (string) $zeile['code'],
            'user_id' => $zeile['user_id'] === null ? null : (int) $zeile['user_id'],
            'geraet'  => $zeile['geraet'] === null ? null : (string) $zeile['geraet'],
        ];
    }

    /**
     * Legt einen neuen Code an und gibt dem Fernseher den Keks dazu.
     *
     * @return array{merkmal: string, code: string, user_id: null, geraet: string}
     */
    private function neu(): array
    {
        $this->database->execute(
            'DELETE FROM tv_kopplung WHERE angelegt < NOW() - INTERVAL ? SECOND',
            [self::GUELTIG]
        );

        $keks   = bin2hex(random_bytes(32));
        $geraet = self::geraetename((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));

        for ($versuch = 0; ; $versuch++) {
            $code = '';

            for ($i = 0; $i < 6; $i++) {
                $code .= self::ZEICHEN[random_int(0, strlen(self::ZEICHEN) - 1)];
            }

            try {
                $this->database->insert('tv_kopplung', [
                    'merkmal' => Auth::pruefwert($keks),
                    'code'    => $code,
                    'geraet'  => $geraet,
                ]);

                break;
            } catch (\PDOException $doppelt) {
                // Derselbe Code ist gerade an einem anderen Fernseher offen.
                if ($versuch >= 5) {
                    throw $doppelt;
                }
            }
        }

        setcookie(self::KEKS, $keks, [
            'expires'  => time() + self::GUELTIG,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => Anfrage::istGesichert(),
        ]);

        return ['merkmal' => Auth::pruefwert($keks), 'code' => $code, 'user_id' => null, 'geraet' => $geraet];
    }

    /** «Fernseher (Tizen 3.0)», soweit die Kennung des Browsers es hergibt. */
    public static function geraetename(string $kennung): string
    {
        return preg_match('/Tizen\s+([0-9.]+)/', $kennung, $treffer) === 1
            ? 'Fernseher (Tizen ' . $treffer[1] . ')'
            : 'Fernseher';
    }

    private function benutzerId(): int
    {
        return (int) ($this->auth->user()['id'] ?? 0);
    }

    private function logger(): Logger
    {
        return new Logger($this->database, 'anmeldung', false);
    }
}
