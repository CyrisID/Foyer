<?php

declare(strict_types=1);

namespace App\Library;

use App\Domain\MediaType;

/**
 * Baut aus den Vorlagen in naming_config die Ziel-Ordner und -Dateinamen.
 *
 * Die Vorlagen benutzen geschweifte Platzhalter, wahlweise mit Formatangabe:
 * {Title}, {Year}, {Quality}, {season:00}, {episode:00}. Die Formatangabe ist
 * eine sprintf-Breite fuer Zahlen, damit aus Staffel 3 "03" wird.
 *
 * Windows verbietet in Dateinamen mehr Zeichen als Linux, und Doppelpunkte
 * kommen in Filmtiteln staendig vor. Deshalb wird jeder Namensbestandteil
 * einzeln bereinigt, nicht der fertige Pfad: sonst wuerde der Doppelpunkt im
 * Laufwerksbuchstaben mitbereinigt.
 */
final class FileNamer
{
    private const ILLEGAL = ['<', '>', '"', '/', '\\', '|', '?', '*'];

    /** @param array<string, mixed> $config Zeile aus naming_config */
    public function __construct(private readonly array $config)
    {
    }

    public function renamingEnabled(): bool
    {
        return (bool) $this->config['rename_files'];
    }

    /** @param array<string, mixed> $item */
    public function itemFolder(array $item): string
    {
        $type     = MediaType::from((string) $item['media_type']);
        $template = $type === MediaType::Movie
            ? (string) $this->config['movie_folder_format']
            : (string) $this->config['series_folder_format'];

        return $this->clean($this->render($template, $this->itemTokens($item)));
    }

    public function seasonFolder(int $season): string
    {
        if ($season === 0) {
            return $this->clean((string) $this->config['specials_folder_format']);
        }

        return $this->clean($this->render(
            (string) $this->config['season_folder_format'],
            ['season' => $season]
        ));
    }

    /**
     * Dateiname eines Films, ohne Endung.
     *
     * @param array<string, mixed> $item
     */
    public function movieFile(array $item, string $quality, ?string $releaseGroup): string
    {
        return $this->clean($this->render((string) $this->config['movie_format'], [
            ...$this->itemTokens($item),
            'Quality'      => $quality,
            'ReleaseGroup' => $releaseGroup ?? '',
        ]));
    }

    /**
     * Dateiname einer oder mehrerer Folgen, ohne Endung.
     *
     * Mehrere Folgen in einer Datei werden zu S05E01E02 zusammengezogen, so wie
     * es die Szene selbst benennt.
     *
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $units
     */
    public function episodeFile(
        array $item,
        int $season,
        array $units,
        string $quality,
        ?string $releaseGroup,
    ): string {
        $numbers = array_map(static fn (array $u): int => (int) $u['number'], $units);
        sort($numbers);

        $titles = [];

        foreach ($units as $unit) {
            if (($unit['title'] ?? null) !== null && $unit['title'] !== '') {
                $titles[] = (string) $unit['title'];
            }
        }

        $rendered = $this->render((string) $this->config['episode_format'], [
            ...$this->itemTokens($item),
            'season'       => $season,
            'episode'      => $numbers,
            'Episode'      => implode(' + ', array_unique($titles)),
            'Quality'      => $quality,
            'ReleaseGroup' => $releaseGroup ?? '',
        ]);

        return $this->clean($rendered);
    }

    /**
     * Ersetzt die Platzhalter. Ist ein Wert leer, verschwinden auch die
     * umgebenden Klammern und Bindestriche, damit keine Reste wie " - []"
     * stehenbleiben.
     *
     * @param array<string, mixed> $tokens
     */
    private function render(string $template, array $tokens): string
    {
        $result = preg_replace_callback(
            '/\{(?<name>[A-Za-z]+)(?::(?<format>0+))?\}/',
            static function (array $match) use ($tokens): string {
                $value = $tokens[$match['name']] ?? null;

                if ($value === null || $value === '') {
                    return '';
                }

                $width = isset($match['format']) && $match['format'] !== ''
                    ? strlen($match['format'])
                    : 0;

                // Mehrere Folgennummern hintereinander: E01E02
                if (is_array($value)) {
                    return implode('E', array_map(
                        static fn (int $n): string => $width > 0 ? sprintf("%0{$width}d", $n) : (string) $n,
                        $value
                    ));
                }

                if ($width > 0 && is_numeric($value)) {
                    return sprintf("%0{$width}d", (int) $value);
                }

                return (string) $value;
            },
            $template
        ) ?? $template;

        // Leergebliebene Klammerpaare und Trennzeichen entfernen.
        $result = preg_replace('/\[\s*\]|\(\s*\)|\{\s*\}/', '', $result) ?? $result;
        $result = preg_replace('/\s*-\s*(?=\s*-|$)/', '', $result) ?? $result;
        $result = preg_replace('/\s{2,}/', ' ', $result) ?? $result;

        return trim($result, " -");
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function itemTokens(array $item): array
    {
        $title = (string) $item['title'];

        return [
            'Title'  => $title,
            'Series' => $title,
            'Movie'  => $title,
            'Year'   => $item['year'] ?? '',
        ];
    }

    /**
     * Macht einen Namensbestandteil unter Windows benutzbar. Anschliessende
     * Punkte und Leerzeichen sind dort ebenfalls verboten, auch wenn der
     * Explorer sie klaglos anzeigt.
     */
    private function clean(string $name): string
    {
        if ((bool) $this->config['replace_illegal_chars']) {
            $name = str_replace(':', (string) $this->config['colon_replacement'], $name);
            $name = str_replace(self::ILLEGAL, '', $name);
        }

        // Steuerzeichen entfernen.
        $name = preg_replace('/[\x00-\x1F]/', '', $name) ?? $name;
        $name = preg_replace('/\s{2,}/', ' ', $name) ?? $name;
        $name = rtrim(trim($name), '. ');

        return $name === '' ? 'Unbenannt' : $name;
    }
}
