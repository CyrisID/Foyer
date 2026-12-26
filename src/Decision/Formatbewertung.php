<?php

declare(strict_types=1);

namespace App\Decision;

use App\Core\Database;

/**
 * Punkte fuer das, was die Qualitaetsstufe nicht sagt.
 *
 * Die Stufe kennt Aufloesung und Quelle — «WEBDL-2160p» — und damit hoert sie
 * auf. Ob eine deutsche Tonspur dabei ist, ob sie synchronisiert oder original
 * ist, ob Atmos draufsteht oder eine Gruppe, der man vertraut: das steht im
 * Namen und war Foyer bisher gleichgueltig. Zwei Fassungen derselben Stufe
 * waren damit gleichwertig, und genommen wurde, was zuerst kam.
 *
 * Ein Format ist eine Handvoll Begriffe und ein Name dafuer. Ein Profil sagt,
 * was ihm ein Format wert ist — Punkte, auch negative. Die Summe der Punkte
 * eines Releases entscheidet dann zwischen gleich guten Fassungen mit.
 *
 * Absichtlich keine regulaeren Ausdruecke: sie sind maechtiger, aber ein
 * falsch gesetzter Ausdruck faellt niemandem auf — er passt einfach nie mehr,
 * und die Bewertung ist still kaputt. Begriffe kann man lesen.
 */
final class Formatbewertung
{
    /** @var list<array{id:int, name:string, begriffe:list<string>, negiert:bool}>|null */
    private ?array $formate = null;

    /** @var array<int, array<int, int>> Profil => Format => Punkte */
    private array $punkte = [];

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Die Punktzahl eines Releases fuer ein Profil.
     *
     * Ohne Formate ist sie null, und dann verhaelt sich Foyer wie vorher.
     */
    public function punkte(string $releaseName, int $profilId): int
    {
        $summe = 0;

        foreach ($this->treffer($releaseName) as $format) {
            $summe += $this->punkteFuer($profilId, $format['id']);
        }

        return $summe;
    }

    /**
     * Welche Formate auf diesen Namen passen.
     *
     * @return list<array{id:int, name:string, begriffe:list<string>, negiert:bool}>
     */
    public function treffer(string $releaseName): array
    {
        $name    = mb_strtolower($releaseName);
        $treffer = [];

        foreach ($this->formate() as $format) {
            if ($format['begriffe'] === []) {
                continue;
            }

            $gefunden = false;

            foreach ($format['begriffe'] as $begriff) {
                if (str_contains($name, $begriff)) {
                    $gefunden = true;
                    break;
                }
            }

            // Ein negiertes Format trifft, wenn KEINER seiner Begriffe
            // vorkommt: «ohne Dubbed» ist genauso eine Aussage wie «mit Atmos».
            if ($gefunden !== $format['negiert']) {
                $treffer[] = $format;
            }
        }

        return $treffer;
    }

    /** @return list<array{id:int, name:string, begriffe:list<string>, negiert:bool}> */
    private function formate(): array
    {
        if ($this->formate !== null) {
            return $this->formate;
        }

        $this->formate = [];

        foreach ($this->database->all('SELECT id, name, specifications FROM custom_format ORDER BY name') as $zeile) {
            $spezifikation = json_decode((string) $zeile['specifications'], true);

            if (!is_array($spezifikation)) {
                continue;
            }

            $this->formate[] = [
                'id'       => (int) $zeile['id'],
                'name'     => (string) $zeile['name'],
                'begriffe' => array_values(array_filter(array_map(
                    static fn ($b): string => mb_strtolower(trim((string) $b)),
                    $spezifikation['begriffe'] ?? []
                ))),
                'negiert'  => (bool) ($spezifikation['negiert'] ?? false),
            ];
        }

        return $this->formate;
    }

    private function punkteFuer(int $profilId, int $formatId): int
    {
        if (!isset($this->punkte[$profilId])) {
            $this->punkte[$profilId] = [];

            foreach ($this->database->all(
                'SELECT format_id, score FROM profile_format_score WHERE profile_id = ?',
                [$profilId]
            ) as $zeile) {
                $this->punkte[$profilId][(int) $zeile['format_id']] = (int) $zeile['score'];
            }
        }

        return $this->punkte[$profilId][$formatId] ?? 0;
    }
}
