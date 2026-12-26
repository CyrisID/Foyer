<?php

declare(strict_types=1);

namespace App\Web;

use App\Core\Database;

/**
 * Persoenliche Darstellungseinstellungen.
 *
 * Sie liegen in app_user.preferences und nicht in einem Cookie, damit sie an
 * jedem Geraet gelten. Das Farbschema wird zusaetzlich in ein Cookie gespiegelt:
 * die Anmeldeseite kennt den Benutzer noch nicht, soll aber schon im richtigen
 * Schema erscheinen.
 */
final class Preferences
{
    private const COOKIE = 'foyer_theme';

    public const STANDARD = [
        'theme'   => 'auto',   // auto, light, dark
        'banner'  => true,     // Begruessungsband auf der Uebersicht
        'view'    => 'list',   // Bestand: list oder poster
        // Welches Qualitaetsprofil die Suche unter Entdecken filtert. 0 heisst
        // "noch nicht gewaehlt", dann gilt das erste Profil.
        'entdecken_profil' => 0,
        // Die Navigation als schmale Leiste aus Symbolen. Umgeschaltet wird
        // am Pfeil in der Navigation selbst oder unter Darstellung.
        'leiste_eingeklappt' => false,
    ];

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * @param array<string, mixed>|null $user
     * @return array<string, mixed>
     */
    public function forUser(?array $user): array
    {
        if ($user === null || ($user['preferences'] ?? null) === null) {
            return [...self::STANDARD, 'theme' => $this->themeFromCookie()];
        }

        $stored = json_decode((string) $user['preferences'], true);

        return is_array($stored) ? [...self::STANDARD, ...$stored] : self::STANDARD;
    }

    /**
     * Merkt einen einzelnen Wert, ohne die uebrigen anzufassen.
     *
     * Gedacht fuer Wahlen, die nebenbei entstehen — etwa das Profil unter
     * Entdecken. Sie gehoeren nicht in das Darstellungsformular, sollen aber
     * genauso am Konto haengen.
     */
    public function merke(int $userId, string $schluessel, mixed $wert): void
    {
        if (!array_key_exists($schluessel, self::STANDARD)) {
            return;
        }

        $benutzer = $this->database->one('SELECT preferences FROM app_user WHERE id = ?', [$userId]);
        $bisher   = json_decode((string) ($benutzer['preferences'] ?? ''), true);
        $bisher   = is_array($bisher) ? $bisher : [];

        $this->database->update(
            'app_user',
            ['preferences' => json_encode([...$bisher, $schluessel => $wert], JSON_UNESCAPED_UNICODE)],
            'id = ?',
            [$userId]
        );
    }

    /** @param array<string, mixed> $werte */
    public function save(int $userId, array $werte): void
    {
        // Was das Formular nicht kennt, bleibt stehen. Ohne diesen Schritt
        // loescht ein Speichern unter Darstellung jede Wahl, die anderswo
        // gemerkt wurde.
        $benutzer = $this->database->one('SELECT preferences FROM app_user WHERE id = ?', [$userId]);
        $bisher   = json_decode((string) ($benutzer['preferences'] ?? ''), true);
        $bisher   = is_array($bisher) ? $bisher : [];

        $sauber = [
            ...$bisher,
            'theme'  => in_array($werte['theme'] ?? '', ['auto', 'light', 'dark'], true)
                ? (string) $werte['theme'] : 'auto',
            'banner' => (bool) ($werte['banner'] ?? true),
            'view'   => ($werte['view'] ?? '') === 'poster' ? 'poster' : 'list',
            'leiste_eingeklappt' => (bool) ($werte['leiste_eingeklappt'] ?? ($bisher['leiste_eingeklappt'] ?? false)),
        ];

        $this->database->update(
            'app_user',
            ['preferences' => json_encode($sauber, JSON_UNESCAPED_UNICODE)],
            'id = ?',
            [$userId]
        );

        setcookie(self::COOKIE, $sauber['theme'], [
            'expires'  => time() + 365 * 24 * 3600,
            'path'     => '/',
            'samesite' => 'Lax',
            // Wie bei den anderen beiden Keksen: ueber HTTPS gehoert er nur
            // ueber HTTPS mit. Er traegt zwar nur «hell» oder «dunkel», aber
            // eine Ausnahme, die man begruenden muss, ist eine zu viel.
            'secure'   => Anfrage::istGesichert(),
        ]);

        $_COOKIE[self::COOKIE] = $sauber['theme'];
    }

    /** Fuer die Anmeldeseite, die den Benutzer noch nicht kennt. */
    public function themeFromCookie(): string
    {
        $wert = (string) ($_COOKIE[self::COOKIE] ?? 'auto');

        return in_array($wert, ['auto', 'light', 'dark'], true) ? $wert : 'auto';
    }
}
