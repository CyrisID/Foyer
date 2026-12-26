<?php

declare(strict_types=1);

namespace App\Download;

use App\Indexer\ReleaseInfo;

interface DownloadClientInterface
{
    /**
     * Welches Kennwort beim letzten add() mitging — und woher es kam.
     *
     * Foyer sucht es in der NZB-Datei, im Releasenamen oder in der Liste.
     * Danach war es weg. Wenn im Ablageordner keine Videodatei landet, ist aber
     * genau das die Frage: lag es am Kennwort, und welches war es?
     *
     * @return array{kennwort: string, quelle: string}|null
     */
    public function letztesKennwort(): ?array;

    /**
     * Ein Kennwort fuer das naechste add(), aus der hinterlegten Liste.
     *
     * Steht es weder in der NZB noch im Namen, hilft nur Probieren. Der Client
     * bekommt EIN Kennwort mit und meldet hinterher, ob es gepasst hat; welche
     * schon dran waren, merkt sich der Aufrufer am Auftrag.
     */
    public function mitKennwort(?string $kennwort): static;

    /**
     * Uebergibt ein Release und liefert die ID beim Client zurueck.
     *
     * @param string|null $dupeKey Was inhaltlich dasselbe meint - Titel plus
     *                             Staffel und Folge. Der Download-Client
     *                             erkennt daran Dubletten.
     * @param int $dupeScore       Wie gut diese Fassung ist. Hoeher gewinnt.
     */
    public function add(
        ReleaseInfo $release,
        string $category,
        int $priority = 0,
        ?string $dupeKey = null,
        int $dupeScore = 0,
    ): string;

    /** @return list<DownloadItem> laufende und abgeschlossene Auftraege */
    public function items(string $category): array;

    public function remove(string $downloadId, bool $deleteData): void;

    /** Kurzer Verbindungstest, liefert die Versionsangabe des Clients. */
    public function test(): string;

    /**
     * Laeuft ueberhaupt etwas?
     *
     * Ein pausierter Client sieht von aussen aus wie ein langsamer: die
     * Warteschlange steht voll da und nichts bewegt sich. Der Unterschied ist
     * aber wesentlich, denn Warten hilft im einen Fall und im anderen nicht.
     *
     * Gefragt wird nach dem, was den Stillstand erklaeren kann: pausiert,
     * Nachbearbeitung angehalten, Platte voll, Kontingent aufgebraucht.
     *
     * @return array{pausiert: bool, grund: string|null, rate: int,
     *               offen_mb: int, platz_mb: int|null}
     */
    public function zustand(): array;

    /** Einen pausierten Client wieder anwerfen. */
    public function fortsetzen(): void;

    /**
     * Einen einzelnen pausierten Auftrag wieder anwerfen.
     *
     * Etwas anderes als {@see fortsetzen()}: der Client kann laufen und
     * trotzdem einen einzelnen Auftrag angehalten haben. Von aussen sieht
     * beides gleich aus — nichts bewegt sich —, aber der globale Schalter hilft
     * dem angehaltenen Auftrag nicht.
     */
    public function auftragFortsetzen(string $downloadId): void;

    /**
     * Einen fertig geladenen Auftrag noch einmal nachbearbeiten lassen.
     *
     * Gebraucht, wenn das Entpacken an fehlendem Platz scheiterte: dann ist
     * der Download vollstaendig, und sobald Platz ist, genuegt ein neuer
     * Anlauf beim Client. NZBGet behaelt dabei die Kennung, SABnzbd kann eine
     * neue vergeben.
     *
     * @return string|null die neue Kennung, oder null wenn sie bleibt
     */
    public function nachbearbeiten(string $downloadId): ?string;

    /**
     * Was der Client selbst ueber seine Verbindungen sagt.
     *
     * Foyer kann pruefen, ob es SEINE Verbindung zum Client verschluesselt —
     * aber nicht, ob der Client seinerseits verschluesselt zum Newsserver
     * spricht. Genau dort liegt aber die Strecke, ueber die die Daten wirklich
     * laufen. Deshalb wird er gefragt.
     *
     * Die Bewertung faellt der Client, nicht der Aufrufer: nur er weiss, ob
     * eine unverschluesselte Strecke ueberhaupt eine Strecke ist — seine
     * eigene Steuerung auf demselben Rechner ist keine.
     *
     * @return list<array{name: string, stufe: string, hinweis: string}>
     *         `stufe` ist «ok», «warn» oder «hinweis».
     */
    public function verbindungen(): array;
}
