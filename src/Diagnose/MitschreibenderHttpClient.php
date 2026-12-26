<?php

declare(strict_types=1);

namespace App\Diagnose;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Legt sich um einen HTTP-Client und schreibt mit, was er tut.
 *
 * Damit laesst sich einem Benutzer zeigen, was tatsaechlich ueber die Leitung
 * ging, statt ihm nur "Verbindung fehlgeschlagen" hinzuwerfen. Der haeufigste
 * Fall ist ohnehin nicht, dass gar nichts geht, sondern dass etwas anderes
 * antwortet als erwartet.
 *
 * Geheimnisse werden vor dem Mitschreiben ersetzt. Ein solches Protokoll
 * landet in Bildschirmfotos und in Hilfeforen; ein API-Schluessel darin waere
 * ein Fehler, den niemand mehr einfangen kann.
 */
final class MitschreibenderHttpClient implements HttpClientInterface
{
    /** @var list<HttpAufruf> */
    private array $aufrufe = [];

    /** @var list<string> */
    private array $geheimnisse = [];

    public function __construct(private readonly HttpClientInterface $innerer)
    {
    }

    /** Diese Zeichenketten werden im Protokoll durch Sterne ersetzt. */
    public function verbirg(string ...$werte): void
    {
        foreach ($werte as $wert) {
            // Sehr kurze Werte nicht maskieren: ein dreistelliges Kennwort
            // waere zwar ein Problem, aber die Maskierung wuerde dann halbe
            // Adressen zerschiessen.
            if (strlen(trim($wert)) >= 6) {
                $this->geheimnisse[] = trim($wert);
            }
        }
    }

    /** @return list<HttpAufruf> */
    public function aufrufe(): array
    {
        return $this->aufrufe;
    }

    public function letzterAufruf(): ?HttpAufruf
    {
        return $this->aufrufe === [] ? null : $this->aufrufe[count($this->aufrufe) - 1];
    }

    public function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        return $this->mitschrift('GET', $this->mitQuery($url, $query),
            fn (): HttpResponse => $this->innerer->get($url, $query, $headers));
    }

    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return $this->mitschrift('POST', $this->mitQuery($url, $query),
            fn (): HttpResponse => $this->innerer->postForm($url, $query, $fields, $headers));
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return $this->mitschrift('POST', $url,
            fn (): HttpResponse => $this->innerer->postJson($url, $payload, $headers));
    }

    /** @param callable(): HttpResponse $arbeit */
    private function mitschrift(string $methode, string $url, callable $arbeit): HttpResponse
    {
        $start = microtime(true);

        try {
            $antwort = $arbeit();
        } catch (\Throwable $fehler) {
            $this->aufrufe[] = new HttpAufruf(
                methode: $methode,
                url: $this->maskiere($url),
                status: 0,
                dauerMs: (int) round((microtime(true) - $start) * 1000),
                auszug: $this->maskiere($fehler->getMessage()),
                fehler: true,
            );

            throw $fehler;
        }

        $this->aufrufe[] = new HttpAufruf(
            methode: $methode,
            url: $this->maskiere($url),
            status: $antwort->status,
            dauerMs: (int) round((microtime(true) - $start) * 1000),
            auszug: $this->maskiere($this->kuerzen($antwort->body)),
            fehler: !$antwort->isSuccess(),
        );

        return $antwort;
    }

    /** @param array<string, string|int|bool|null> $query */
    private function mitQuery(string $url, array $query): string
    {
        return $query === [] ? $url : $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    private function maskiere(string $text): string
    {
        foreach ($this->geheimnisse as $geheimnis) {
            $text = str_replace($geheimnis, str_repeat('*', 8), $text);
            $text = str_replace(rawurlencode($geheimnis), str_repeat('*', 8), $text);
        }

        return $text;
    }

    /**
     * Kuerzt eine Antwort auf ein lesbares Mass.
     *
     * Der Anfang genuegt: dort steht bei XML wie bei JSON, ob es eine
     * Fehlermeldung ist. Eine vollstaendige Newznab-Antwort waere hunderte
     * Kilobyte gross und im Browser unlesbar.
     */
    private function kuerzen(string $rumpf, int $grenze = 600): string
    {
        $rumpf = trim($rumpf);

        if ($rumpf === '') {
            return '(leere Antwort)';
        }

        // Zeilenumbrüche und Einrückung zusammenfassen, damit auch bei
        // formatiertem XML etwas Aussagekräftiges in die Grenze passt.
        $rumpf = (string) preg_replace('/\s+/u', ' ', $rumpf);

        return mb_strlen($rumpf) <= $grenze
            ? $rumpf
            : mb_substr($rumpf, 0, $grenze) . ' …';
    }
}
