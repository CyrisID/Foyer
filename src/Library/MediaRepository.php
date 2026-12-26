<?php

declare(strict_types=1);

namespace App\Library;

use App\Core\Database;
use App\Domain\MediaType;
use App\Parser\ParsedRelease;

/**
 * Alle Schreibzugriffe auf die Bibliothek an einer Stelle.
 *
 * Hier zahlt sich das vereinheitlichte Datenmodell aus: Film und Serie
 * unterscheiden sich nur darin, ob eine Einheit eine Staffel und eine
 * Folgennummer hat. Alles darunter, also Datei und Verknüpfung, ist identisch.
 */
final class MediaRepository
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Eintraege mit diesem bereinigten Titel — ueber den Titel selbst oder
     * ueber einen Alias.
     *
     * Die Abfrage braucht auch der ReleaseMatcher. Was danach mit den
     * Kandidaten geschieht, ist an beiden Stellen absichtlich verschieden:
     * beim Einlesen eines Ordners darf ein Jahr danebenliegen, bei einem
     * Release nicht. Deshalb nur die Abfrage gemeinsam, nicht die Regel.
     */
    public const KANDIDATEN = 'SELECT i.* FROM media_item i
              WHERE i.media_type = ? AND i.clean_title = ?
           UNION
             SELECT i.* FROM media_item i
               JOIN media_alias a ON a.item_id = i.id
              WHERE i.media_type = ? AND a.clean_title = ?';

    /**
     * Sucht einen vorhandenen Eintrag über den normalisierten Titel.
     *
     * Das Jahr wird nur als zusätzliche Bestätigung genutzt, nicht als
     * Bedingung: viele Ordner tragen kein Jahr, und ein Treffer ohne Jahr ist
     * besser als ein doppelt angelegter Eintrag.
     *
     * @return array<string, mixed>|null
     */
    public function findItem(MediaType $type, string $cleanTitle, ?int $year): ?array
    {
        $candidates = $this->database->all(
            self::KANDIDATEN,
            [$type->value, $cleanTitle, $type->value, $cleanTitle]
        );

        if ($candidates === []) {
            return null;
        }

        if ($year !== null) {
            foreach ($candidates as $candidate) {
                if ((int) $candidate['year'] === $year) {
                    return $candidate;
                }
            }

            // Ein Jahr daneben ist meist derselbe Titel mit anderer
            // Erstausstrahlung, zwei Jahre daneben ein anderer Film.
            foreach ($candidates as $candidate) {
                if ($candidate['year'] !== null && abs((int) $candidate['year'] - $year) <= 1) {
                    return $candidate;
                }
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate['year'] === null) {
                return $candidate;
            }
        }

        return $year === null ? $candidates[0] : null;
    }

    /** @return array<string, mixed> */
    public function createItem(
        MediaType $type,
        ParsedRelease $parsed,
        string $path,
        int $rootFolderId,
        int $qualityProfileId,
    ): array {
        $title = $parsed->title;

        $id = $this->database->insert('media_item', [
            'media_type'         => $type->value,
            'title'              => $title,
            'sort_title'         => $this->sortTitle($title),
            'clean_title'        => $parsed->cleanTitle,
            'year'               => $parsed->year,
            'status'             => 'unknown',
            'path'               => $path,
            'root_folder_id'     => $rootFolderId,
            'quality_profile_id' => $qualityProfileId,
            'monitored'          => 1,
            'series_type'        => 'standard',
            // last_info_sync bleibt leer. Daran erkennt der spätere
            // Metadatenabgleich, welche Einträge noch nie nachgeschlagen wurden.
            'last_info_sync'     => null,
        ]);

        return $this->database->one('SELECT * FROM media_item WHERE id = ?', [$id]) ?? [];
    }

    /**
     * Zieht den gespeicherten Pfad nach, wenn der Ordner umbenannt oder
     * verschoben wurde. Ohne das zeigen alle relativen Dateipfade ins Leere und
     * der nächste Durchlauf würde die Dateien für verschwunden halten.
     */
    public function updatePathIfMoved(int $itemId, string $currentPath, string $folder): bool
    {
        if (self::gleicherPfad($currentPath, $folder)) {
            return false;
        }

        $this->database->update('media_item', ['path' => $folder], 'id = ?', [$itemId]);

        return true;
    }

    /** Unter Windows sind «D:\Medien\Filme» und «d:/medien/filme» derselbe Ordner. */
    public static function gleicherPfad(string $a, string $b): bool
    {
        $a = rtrim($a, '/\\');
        $b = rtrim($b, '/\\');

        if (DIRECTORY_SEPARATOR === '\\') {
            return strcasecmp(strtr($a, '/', '\\'), strtr($b, '/', '\\')) === 0;
        }

        return $a === $b;
    }

    /** Staffel anlegen oder holen. Staffel 0 ist für Specials vorgesehen. */
    public function ensureGroup(int $itemId, int $number): int
    {
        $existing = $this->database->scalar(
            'SELECT id FROM media_group WHERE item_id = ? AND number = ?',
            [$itemId, $number]
        );

        if ($existing !== null) {
            return (int) $existing;
        }

        return $this->database->insert('media_group', [
            'item_id'   => $itemId,
            'number'    => $number,
            'title'     => $number === 0 ? 'Specials' : sprintf('Staffel %d', $number),
            'monitored' => 1,
        ]);
    }

    /**
     * Die abrufbare Einheit. Bei einem Film genau eine Zeile ohne Staffel und
     * ohne Nummer, bei einer Serie eine Zeile je Folge.
     */
    public function ensureUnit(int $itemId, ?int $groupId, ?int $number, ?string $airDate = null): int
    {
        $existing = $this->database->scalar(
            'SELECT id FROM media_unit WHERE item_id = ? AND group_id <=> ? AND number <=> ?',
            [$itemId, $groupId, $number]
        );

        if ($existing !== null) {
            return (int) $existing;
        }

        return $this->database->insert('media_unit', [
            'item_id'   => $itemId,
            'group_id'  => $groupId,
            'number'    => $number,
            'air_date'  => $airDate,
            'monitored' => 1,
        ]);
    }

    public function findUnitByAirDate(int $itemId, string $airDate): ?int
    {
        $id = $this->database->scalar(
            'SELECT id FROM media_unit WHERE item_id = ? AND air_date = ?',
            [$itemId, $airDate]
        );

        return $id === null ? null : (int) $id;
    }

    public function fileExists(int $itemId, string $relativePath): ?int
    {
        $id = $this->database->scalar(
            'SELECT id FROM media_file WHERE item_id = ? AND relative_path = ?',
            [$itemId, $relativePath]
        );

        return $id === null ? null : (int) $id;
    }

    /** @param list<int> $unitIds */
    public function addFile(
        int $itemId,
        array $unitIds,
        string $relativePath,
        int $size,
        int $qualityId,
        int $revision,
        ?string $releaseGroup,
        string $sceneName,
        ?\App\Media\MediaInfo $medien = null,
    ): int {
        return $this->database->transaction(
            function (Database $db) use ($itemId, $unitIds, $relativePath, $size, $qualityId, $revision, $releaseGroup, $sceneName, $medien): int {
                $fileId = $db->insert('media_file', [
                    'item_id'          => $itemId,
                    'relative_path'    => $relativePath,
                    'size'             => $size,
                    'quality_id'       => $qualityId,
                    'quality_revision' => $revision,
                    'release_group'    => $releaseGroup,
                    'scene_name'       => $sceneName,
                    ...\App\Media\MediaInfo::spalten($medien),
                ]);

                foreach ($unitIds as $unitId) {
                    $db->execute(
                        'INSERT IGNORE INTO unit_file (unit_id, file_id) VALUES (?, ?)',
                        [$unitId, $fileId]
                    );
                }

                return $fileId;
            }
        );
    }

    public function updateFileSize(int $fileId, int $size): void
    {
        $this->database->update('media_file', ['size' => $size], 'id = ?', [$fileId]);
    }

    /**
     * Entfernt Dateieinträge, deren Datei nicht mehr auf der Platte liegt.
     *
     * @return int Anzahl der entfernten Einträge
     */
    public function removeVanishedFiles(int $itemId, string $itemPath): int
    {
        $known   = $this->database->all(
            'SELECT id, relative_path FROM media_file WHERE item_id = ?',
            [$itemId]
        );
        $removed = 0;

        foreach ($known as $file) {
            $full = rtrim($itemPath, '/\\') . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, (string) $file['relative_path']);

            if (is_file($full)) {
                continue;
            }

            $this->database->execute('DELETE FROM media_file WHERE id = ?', [$file['id']]);
            $removed++;
        }

        return $removed;
    }

    public function defaultQualityProfileId(): int
    {
        $id = $this->database->scalar('SELECT id FROM quality_profile ORDER BY id ASC LIMIT 1');

        if ($id === null) {
            throw new \RuntimeException('Es ist kein Qualitätsprofil vorhanden. Ist das Schema vollständig?');
        }

        return (int) $id;
    }

    /** @return list<array<string, mixed>> */
    public function rootFolders(): array
    {
        return $this->database->all('SELECT * FROM root_folder ORDER BY id ASC');
    }

    /**
     * Sortiertitel ohne führenden Artikel, damit "Der Titel" bei T einsortiert
     * wird und nicht bei D.
     */
    private function sortTitle(string $title): string
    {
        $sort = mb_strtolower($title, 'UTF-8');

        return preg_replace('/^(?:a|an|the|der|die|das|le|la|les|el|il)\s+/u', '', $sort) ?? $sort;
    }
}
