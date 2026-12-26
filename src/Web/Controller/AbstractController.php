<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Core\Config;
use App\Core\Database;
use App\Task\CommandQueue;
use App\Web\Auth;
use App\Web\Csrf;
use App\Web\Preferences;
use Twig\Environment;

/**
 * Gemeinsamer Rumpf aller Controller: Zugriff auf Datenbank, Vorlagen,
 * Anmeldung und Auftragswarteschlange, dazu die ueblichen Antwortformen.
 */
abstract class AbstractController
{
    /** Die Twig-Umgebung, oder bis zum ersten Rendern die Fabrik dafuer. */
    private Environment|\Closure $vorlagen;

    /**
     * @param Environment|\Closure(): Environment $twig Die Umgebung selbst oder
     *        eine Fabrik: der Front-Controller baut sie erst, wenn eine Seite
     *        gerendert wird. Antworten als JSON, Umleitungen und Aktionen
     *        brauchen sie nicht, und ihr Aufbau kostet mehr als jede Abfrage.
     */
    public function __construct(
        protected readonly Database $database,
        protected readonly Config $config,
        Environment|\Closure $twig,
        protected readonly Auth $auth,
        protected readonly Csrf $csrf,
        protected readonly CommandQueue $queue,
        protected readonly string $urlBase,
    ) {
        $this->vorlagen = $twig;
    }

    /** Die Twig-Umgebung, beim ersten Bedarf gebaut. */
    protected function twig(): Environment
    {
        if ($this->vorlagen instanceof \Closure) {
            $this->vorlagen = ($this->vorlagen)();
        }

        return $this->vorlagen;
    }

    /**
     * Rendert eine Seite — auf dem Telefon die eigene Fassung, wenn es eine gibt.
     *
     * Die Handyansicht ist keine zusammengeschobene Schreibtischansicht,
     * sondern eine eigene Ordnung: Poster fuehren, gescrollt wird waagerecht
     * in Reihen. Das braucht anderes Markup, nicht nur andere Regeln.
     *
     * Wo es keine eigene Fassung gibt — Einstellungen, Systemseite, Assistent
     * — bleibt es bei der gewohnten. Sie auf Telefongroesse zu schrumpfen
     * waere schlechter als sie zu lassen: dort steht Text, der gelesen werden
     * muss, und kein Bild, das man erkennt.
     *
     * @param array<string, mixed> $data
     */
    protected function render(string $template, array $data = []): string
    {
        $user = $this->auth->user();

        $handy     = \App\Web\Anfrage::istHandy();
        $eigene    = $handy && $this->twig()->getLoader()->exists('handy/' . $template);
        $rueckfall = $handy && !$eigene;

        if ($eigene) {
            $template = 'handy/' . $template;
        }

        // Am Fernseher die Fassung fuer die Fernbedienung, wo es eine gibt.
        // Wo nicht — Einstellungen, System —, bleibt es bei der gewohnten.
        $tv = \App\Web\Anfrage::istTv() && $this->twig()->getLoader()->exists('tv/' . $template);

        if ($tv) {
            $template = 'tv/' . $template;
        }

        return $this->twig()->render($template, [
            // Die Einstellungen stehen zuerst, damit eine Seite sie bei Bedarf
            // ueberschreiben kann.
            'prefs'      => (new Preferences($this->database))->forUser($user),
            // Offene Anträge als Zahl an «Anträge» in der Navigation. Nur für
            // Verwalter: wer nicht freigeben darf, dem sagt die Zahl nichts.
            // Die Handyansicht hat keine Stelle dafür.
            'pending_requests' => !$eigene && $user !== null && $this->auth->hasRole('manager')
                ? (int) $this->database->scalar("SELECT COUNT(*) FROM request WHERE status = 'pending'")
                : 0,
            ...$data,
            'user'       => $user,
            'csrf_token' => $this->csrf->token(),
            'is_manager' => $this->auth->hasRole('manager'),
            'is_admin'   => $this->auth->hasRole('admin'),
            'handy'      => $handy,
            // Seiten ohne eigene Handyfassung — Einstellungen, System,
            // Assistent — bekommen wenigstens ein brauchbares Geruest: ohne
            // das stuende die Seitenleiste quer ueber dem Inhalt.
            'handy_rueckfall' => $rueckfall,
            'tv'              => $tv,
        ]);
    }

    protected function json(mixed $payload, int $status = 200): string
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    protected function redirect(string $path): string
    {
        header('Location: ' . $this->urlBase . $path);

        return '';
    }

    /** Bricht mit 403 ab, wenn die Rolle nicht reicht. */
    protected function requireRole(string $minimum): void
    {
        if (!$this->auth->hasRole($minimum)) {
            throw new \App\Web\AccessDenied('Dafür fehlen dir die Rechte.');
        }
    }

    protected function requireCsrf(): void
    {
        if (!$this->csrf->check()) {
            throw new \App\Web\AccessDenied('Die Anfrage kam nicht von dieser Seite. Lade die Seite neu.');
        }
    }

    /**
     * Der Vorspann jeder Aktion, die etwas aendert: die Rolle muss reichen,
     * und die Anfrage muss von dieser Seite kommen. Stand bis 0.8.29 in 53
     * Aktionen als zwei Zeilen.
     */
    protected function darfAendern(string $minimum): void
    {
        $this->requireRole($minimum);
        $this->requireCsrf();
    }

    protected function param(string $name, string $default = ''): string
    {
        return trim((string) ($_GET[$name] ?? $_POST[$name] ?? $default));
    }
}
