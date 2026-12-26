<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Plex\PlexSettings;
use App\Web\Preferences;

final class AuthController extends AbstractController
{
    public function form(): string
    {
        if ($this->auth->isLoggedIn()) {
            return $this->redirect('/');
        }

        // Am Fernseher meldet man sich mit einem Code an, nicht mit Kennwort.
        if (\App\Web\Anfrage::istTv()) {
            return $this->redirect('/login/tv');
        }

        return $this->anmeldeseite();
    }

    public function login(): string
    {
        if (!$this->csrf->check()) {
            return $this->anmeldeseite('Die Anmeldung ist abgelaufen. Versuch es noch einmal.');
        }

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        // Erst die Bremse, dann die Pruefung: waere es umgekehrt, verriete die
        // Dauer der Antwort, ob es das Konto gibt.
        $bremse = new \App\Web\Anmeldebremse($this->database);
        $warte  = $bremse->wartezeit($username);

        if ($warte > 0) {
            // Auch der abgewiesene Versuch zaehlt. Sonst bliebe der Zaehler
            // stehen und die Wartezeit bei zwei Sekunden — wer alle zwei
            // Sekunden neu anklopft, kaeme so auf dreissig Versuche je Minute
            // und die Bremse waere eine Zierde. So verdoppelt sich die
            // Wartezeit mit jedem Anklopfen bis zur Obergrenze.
            $bremse->merken($username, false);

            (new \App\Core\Logger($this->database, 'anmeldung', false))->warn(sprintf(
                'Zu viele Fehlversuche für «%s», noch %d Sekunden gesperrt.',
                $username === '' ? '(ohne Namen)' : $username,
                $warte
            ));

            // Die Wartezeit geht mit: die Seite zählt sie herunter und gibt
            // den Knopf danach selbst frei, statt dass man raten und neu laden
            // muss.
            return $this->anmeldeseite(sprintf(
                'Zu viele Fehlversuche. Warte %s, dann geht es weiter.',
                $warte >= 60
                    ? sprintf('%d Minuten', (int) ceil($warte / 60))
                    : sprintf('%d Sekunden', $warte)
            ), $username, $warte);
        }

        $angemeldet = $this->auth->attempt($username, $password);
        $bremse->merken($username, $angemeldet !== null);

        if ($angemeldet !== null) {
            $this->auth->pruneSessions();

            // Schema ins Cookie spiegeln, damit die Anmeldeseite beim naechsten
            // Mal gleich richtig erscheint.
            $gespeichert = json_decode((string) ($angemeldet['preferences'] ?? ''), true);

            if (is_array($gespeichert) && isset($gespeichert['theme'])) {
                setcookie('foyer_theme', (string) $gespeichert['theme'], [
                    'expires' => time() + 365 * 24 * 3600, 'path' => '/', 'samesite' => 'Lax',
                    // Wie in Preferences::save(): ueber HTTPS nur ueber HTTPS.
                    'secure'  => \App\Web\Anfrage::istGesichert(),
                ]);
            }

            return $this->redirect($this->nachAnmeldung((string) $angemeldet['role']));
        }

        // Kurze Verzoegerung bremst automatisiertes Durchprobieren, ohne
        // einen Benutzer merklich aufzuhalten.
        usleep(400_000);

        return $this->anmeldeseite('Benutzername oder Kennwort stimmt nicht.', $username);
    }

    /**
     * Wohin es nach der Anmeldung geht: zur Uebersicht, nach einer frischen
     * Einrichtung zum Assistenten. Der steht in keinem Menue, und der Installer
     * kann nicht unmittelbar zu ihm fuehren, weil die Anmeldung dazwischenliegt.
     * Ist der Assistent durchlaufen oder schon ein Indexer oder ein
     * Download-Client eingetragen, bleibt es bei der Uebersicht.
     */
    private function nachAnmeldung(string $rolle): string
    {
        $offen = $rolle === 'admin'
            && $this->config->setting(WizardController::ABGESCHLOSSEN) !== '1'
            && $this->database->scalar('SELECT 1 FROM indexer LIMIT 1') === null
            && $this->database->scalar('SELECT 1 FROM download_client LIMIT 1') === null;

        return $offen ? '/assistent' : '/';
    }

    /**
     * Die Anmeldeseite. An einer Stelle gebuendelt, weil sie an drei Stellen
     * dargestellt wird und dabei schon einmal auseinandergelaufen ist: eine
     * Fassung kannte weder Farbschema noch Plex-Knopf.
     */
    private function anmeldeseite(?string $fehler = null, string $benutzername = '', int $warte = 0): string
    {
        // Eine Fassung fuer beide Ansichten. Es gab kurzzeitig eine eigene
        // Handyfassung; sie unterschied sich nur in zwei Kopfzeilen und war
        // nach zwei Versionen bereits auseinandergelaufen.
        return $this->twig()->render('login.twig', [
            'csrf_token' => $this->csrf->token(),
            'error'      => $fehler,
            'username'   => $benutzername,
            'warte'      => $warte,
            'theme'      => (new Preferences($this->database))->themeFromCookie(),
            'plex'       => PlexSettings::aus($this->config),
        ]);
    }

    /**
     * Abmelden, nur per Formular mit dem CSRF-Merkmal.
     *
     * Bis 0.8.19 war es ein Verweis, und den konnte jede fremde Seite aufrufen
     * lassen, etwa als Bild. Fehlt das Merkmal, bleibt die Sitzung bestehen.
     */
    public function logout(): string
    {
        if (!$this->csrf->check()) {
            return $this->redirect('/');
        }

        $this->auth->logout();

        return $this->redirect('/login');
    }

    /** Ein Aufruf per Verweis meldet nicht mehr ab, er fuehrt zur Uebersicht. */
    public function logoutVerweis(): string
    {
        return $this->redirect('/');
    }
}
