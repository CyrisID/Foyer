<?php

declare(strict_types=1);

namespace App\Task\Handler;

use App\Domain\MediaType;
use App\Library\FileScanner;
use App\Library\MediaRepository;
use App\Library\ScannedFile;
use App\Library\ScanResult;
use App\Parser\ParsedRelease;
use App\Parser\ReleaseParser;
use App\Task\AbstractTask;
use App\Task\TaskProgress;

/**
 * Liest vorhandene Ordner ein und überführt sie in die Bibliothek.
 *
 * Der Kniff liegt in der Reihenfolge der Entscheidungen. Nicht die einzelne
 * Datei bestimmt, ob ein Ordner ein Film oder eine Serie ist, sondern der
 * Ordner als Ganzes: sobald irgendeine Datei darin eine Staffel- oder
 * Folgenangabe trägt, ist es eine Serie. Damit fällt eine einzelne schlecht
 * benannte Datei nicht ins Gewicht, und "Serientitel/Staffel 03/episode.mkv"
 * landet nicht als Film namens "episode" in der Bibliothek.
 *
 * Der Ordnername liefert außerdem den Titel. Dateinamen sind unzuverlässig,
 * Ordnernamen fast immer sauber. Aus der Datei kommen nur Staffel, Folge und
 * Qualität.
 */
final class ScanLibraryTask extends AbstractTask
{
    private FileScanner $scanner;
    private ReleaseParser $parser;
    private MediaRepository $repository;

    private ?\App\Media\MediaInfoReader $leser = null;

    /** Ausgelagert, damit Tests einen Ersatz einsetzen können. */
    protected function medienleser(): \App\Media\MediaInfoReader
    {
        return $this->leser ??= new \App\Media\MediaInfoReader(
            \App\Media\Ffprobe::nachEinstellung(dirname(__DIR__, 3), $this->config)
        );
    }

    /**
     * Berichtigt die aus dem Namen geratene Qualität mit dem, was in der Datei
     * steht.
     *
     * Berichtigt wird nur die Auflösung, nicht die Quelle: ob etwas von einer
     * Bluray oder aus dem Netz stammt, sieht man der Datei nicht an, dem Namen
     * dagegen schon. Beides zusammen ergibt die genauere Angabe als jedes für
     * sich.
     */
    private function berichtige(
        ?\App\Parser\ParsedQuality $ausDemNamen,
        ?\App\Media\MediaInfo $medien,
        string $pfad,
    ): ?\App\Parser\ParsedQuality {
        $hoehe = $medien?->normierteHoehe();

        if ($hoehe === null) {
            return $ausDemNamen;
        }

        // Sagt der Name gar nichts, entscheidet die Messung allein — mit
        // Ton und Bitrate, nicht nur der Aufloesung. Bis 0.8.12 wurde dann
        // WEBDL angenommen; die Stufe stand damit fest, und die Ableitung aus
        // der Messung (QualitaetAusMessung) kam nie mehr zum Zug. Ein Remux mit
        // TrueHD galt als WEBDL, und jedes Bluray-Release als Aufwertung.
        if ($ausDemNamen === null || $ausDemNamen->qualityId === 0) {
            $gemessen = (new \App\Media\QualitaetAusMessung($this->database))
                ->fuer(\App\Media\MediaInfo::spalten($medien));

            if ($gemessen > 0) {
                $this->logger->debug(sprintf(
                    '%s: keine Qualität im Namen, aus der Messung abgeleitet (%d).',
                    $pfad,
                    $gemessen
                ));

                return new \App\Parser\ParsedQuality($gemessen, $ausDemNamen === null ? 1 : $ausDemNamen->revision, 'messung', $hoehe);
            }
        }

        $berichtigt = \App\Domain\Quality::mitAufloesung(
            $ausDemNamen?->qualityId ?? 0,
            $hoehe
        );

        if ($berichtigt === ($ausDemNamen?->qualityId ?? 0)) {
            return $ausDemNamen;
        }

        $this->logger->debug(sprintf(
            '%s: Auflösung aus der Datei %dp statt %s aus dem Namen.',
            $pfad,
            $hoehe,
            $ausDemNamen === null || $ausDemNamen->qualityId === 0 ? 'unbekannt' : (string) $ausDemNamen->qualityId
        ));

        return new \App\Parser\ParsedQuality(
            $berichtigt,
            $ausDemNamen?->revision ?? 1,
            $ausDemNamen?->source ?? 'unbekannt',
            $hoehe
        );
    }

    /** @param array<string, mixed> $body */
    public function run(array $body, TaskProgress $progress): void
    {
        $this->scanner    = new FileScanner();
        $this->parser     = new ReleaseParser();
        $this->repository = new MediaRepository($this->database);

        $result  = new ScanResult();
        $folders = $this->repository->rootFolders();

        if (isset($body['root_folder_id'])) {
            $folders = array_values(array_filter(
                $folders,
                static fn (array $f): bool => (int) $f['id'] === (int) $body['root_folder_id']
            ));
        }

        if ($folders === []) {
            $this->logger->warn('Kein Wurzelordner eingerichtet, es gibt nichts einzulesen.');
            $progress->report(100, 'Kein Wurzelordner eingerichtet.');

            return;
        }

        // Einmal nach dem Update (Migration 038): was der Scan bis 0.8.12 als
        // WEBDL angenommen hat, aus der Messung neu bestimmen.
        if ($this->config->setting('qualitaet_nachpruefen') !== null) {
            $this->qualitaetNachpruefen();
            $this->config->loeschen('qualitaet_nachpruefen');
        }

        $profileId = $this->repository->defaultQualityProfileId();
        $total     = count($folders);

        foreach ($folders as $index => $root) {
            $path = (string) $root['path'];

            if (!is_dir($path)) {
                $this->logger->warn("Wurzelordner $path ist nicht erreichbar und wird übersprungen.");
                $result->note("Nicht erreichbar: $path");
                continue;
            }

            $progress->report(
                (int) round($index / $total * 100),
                "Lese $path ein."
            );

            $this->scanRoot($root, $profileId, $result, $progress);

            $this->database->update(
                'root_folder',
                ['last_checked' => date('Y-m-d H:i:s'), 'free_space' => $this->freeSpace($path)],
                'id = ?',
                [$root['id']]
            );
        }

        $progress->report(100, $result->summary());
        $this->logger->info('Bestandsaufnahme beendet: ' . $result->summary());

        foreach ($result->skipped as $note) {
            $this->logger->debug($note);
        }
    }

    /** @param array<string, mixed> $root */
    private function scanRoot(array $root, int $profileId, ScanResult $result, TaskProgress $progress): void
    {
        $rootId   = (int) $root['id'];
        $rootPath = (string) $root['path'];
        $folders  = $this->scanner->itemFolders($rootPath);
        $count    = count($folders);

        foreach ($folders as $position => $folder) {
            $result->foldersSeen++;

            if ($position % 25 === 0) {
                $progress->report(
                    (int) round($position / max($count, 1) * 100),
                    sprintf('%s (%d von %d)', basename($folder), $position + 1, $count)
                );
            }

            $this->scanItemFolder($folder, $rootId, $rootPath, $profileId, $result);
        }

        // Filme, die ohne eigenen Ordner direkt im Wurzelverzeichnis liegen.
        foreach ($this->scanner->looseFiles($rootPath) as $file) {
            $result->filesSeen++;
            $this->scanLooseFile($file, $rootId, $rootPath, $profileId, $result);
        }
    }

    private function scanItemFolder(
        string $folder,
        int $rootId,
        string $rootPath,
        int $profileId,
        ScanResult $result,
    ): void {
        $files = $this->scanner->videoFiles($folder);

        if ($files === []) {
            $result->note('Keine Videodateien in ' . basename($folder));

            return;
        }

        $result->filesSeen += count($files);

        // Jede Datei einmal durch den Parser, dann anhand aller Ergebnisse
        // gemeinsam entscheiden, worum es sich handelt.
        $parsedFiles = [];
        $isSeries    = false;

        foreach ($files as $file) {
            $parsed = $this->parser->parse($file->nameWithoutExtension());

            if ($parsed !== null && $this->hasEpisodeMarker($parsed)) {
                $isSeries = true;
            }

            $parsedFiles[] = [$file, $parsed];
        }

        // Ein Staffelordner ist ein ebenso deutliches Zeichen wie S01E01.
        if (!$isSeries && $this->hasSeasonFolder($files)) {
            $isSeries = true;
        }

        $type       = $isSeries ? MediaType::Series : MediaType::Movie;
        $folderInfo = $this->parseFolderName(basename($folder), $type);

        if ($folderInfo === null) {
            $result->unparsable++;
            $result->note('Ordnername nicht deutbar: ' . basename($folder));

            return;
        }

        $item = $this->repository->findItem($type, $folderInfo->cleanTitle, $folderInfo->year);

        if ($item === null) {
            $item = $this->repository->createItem($type, $folderInfo, $folder, $rootId, $profileId);
            $result->itemsCreated++;
            $this->logger->info(sprintf(
                '%s angelegt: %s%s',
                $type->label(),
                $folderInfo->title,
                $folderInfo->year !== null ? " ({$folderInfo->year})" : ''
            ));
        } else {
            $result->itemsMatched++;

            if ($this->repository->updatePathIfMoved((int) $item['id'], (string) $item['path'], $folder)) {
                $this->logger->info(sprintf('Pfad von %s nachgezogen: %s', $item['title'], $folder));
            }
        }

        $itemId = (int) $item['id'];

        foreach ($parsedFiles as [$file, $parsed]) {
            $this->importFile($itemId, $folder, $type, $file, $parsed, $folderInfo, $result);
        }

        $result->filesRemoved += $this->repository->removeVanishedFiles($itemId, $folder);
    }

    private function scanLooseFile(
        ScannedFile $file,
        int $rootId,
        string $rootPath,
        int $profileId,
        ScanResult $result,
    ): void {
        $parsed = $this->parser->parse($file->nameWithoutExtension());

        if ($parsed === null) {
            $result->unparsable++;
            $result->note('Datei nicht deutbar: ' . $file->filename);

            return;
        }

        // Eine Serienfolge ohne eigenen Ordner lässt sich nicht sicher
        // zuordnen, weil der Serientitel aus dem Dateinamen kommen müsste und
        // dort oft verstümmelt ist. Solche Dateien bleiben liegen.
        if ($parsed->mediaType === MediaType::Series) {
            $result->note('Serienfolge ohne Ordner übersprungen: ' . $file->filename);

            return;
        }

        $item = $this->repository->findItem(MediaType::Movie, $parsed->cleanTitle, $parsed->year);

        if ($item === null) {
            $item = $this->repository->createItem(MediaType::Movie, $parsed, $rootPath, $rootId, $profileId);
            $result->itemsCreated++;
        } else {
            $result->itemsMatched++;
        }

        $this->importFile((int) $item['id'], $rootPath, MediaType::Movie, $file, $parsed, $parsed, $result);
    }

    private function importFile(
        int $itemId,
        string $itemPath,
        MediaType $type,
        ScannedFile $file,
        ?ParsedRelease $parsed,
        ParsedRelease $folderInfo,
        ScanResult $result,
    ): void {
        // Fortschritt gibt es nur alle 25 Ordner; beim ersten Einlesen sind das
        // viele Dateien, und jede wird gemessen.
        \App\Task\Puls::schlage($this->database);

        $existing = $this->repository->fileExists($itemId, $file->relativePath);

        if ($existing !== null) {
            $this->repository->updateFileSize($existing, $file->size);
            $result->filesKnown++;

            return;
        }

        $unitIds = $type === MediaType::Movie
            ? [$this->repository->ensureUnit($itemId, null, null)]
            : $this->unitsForEpisode($itemId, $file, $parsed);

        if ($unitIds === []) {
            $result->unparsable++;
            $result->note('Keine Folge erkennbar: ' . $file->relativePath);

            return;
        }

        // Qualität aus dem Dateinamen; sagt der nichts, hilft der Ordnername.
        $quality = $parsed?->quality;

        if ($quality === null || $quality->qualityId === 0) {
            $quality = $folderInfo->quality;
        }

        // Und dann die Datei selbst befragen. Namen lügen: eine Datei heisst
        // «1080p» und ist eine hochskalierte DVD, oder sie heisst gar nichts
        // und ist 4K. Wer nach dem Muster «Film (2024).mkv» ablegt, hat im
        // Namen überhaupt keine Angabe.
        $medien  = $this->medienleser()->lies($file->path);
        $quality = $this->berichtige($quality, $medien, $file->relativePath);

        $this->repository->addFile(
            itemId:       $itemId,
            unitIds:      $unitIds,
            relativePath: $file->relativePath,
            size:         $file->size,
            qualityId:    $quality?->qualityId ?? 0,
            revision:     $quality?->revision ?? 1,
            releaseGroup: $parsed?->releaseGroup,
            sceneName:    $file->nameWithoutExtension(),
            medien:       $medien,
        );

        $result->filesImported++;
    }

    /**
     * Ordnet eine Datei einer oder mehreren Folgen zu. Eine Datei kann mehrere
     * Folgen enthalten, deshalb eine Liste.
     *
     * @return list<int>
     */
    private function unitsForEpisode(int $itemId, ScannedFile $file, ?ParsedRelease $parsed): array
    {
        if ($parsed === null) {
            return [];
        }

        if ($parsed->airDate !== null) {
            $existing = $this->repository->findUnitByAirDate($itemId, $parsed->airDate);

            return [$existing ?? $this->repository->ensureUnit($itemId, null, null, $parsed->airDate)];
        }

        // Eine Durchnummerierung wie bei Anime («Folge 105») ordnet nichts
        // zu: keine Metadatenquelle liefert sie, die Spalte absolute_number
        // blieb immer leer. Die Abfrage danach fand deshalb nie etwas.
        if ($parsed->episodeNumbers === []) {
            return [];
        }

        // Fehlt die Staffelangabe im Dateinamen, liefert sie oft der
        // uebergeordnete Ordner: "Staffel 03" oder "Season 3".
        $season = $parsed->seasonNumber ?? $this->seasonFromPath($file->relativePath);

        if ($season === null) {
            return [];
        }

        $groupId = $this->repository->ensureGroup($itemId, $season);
        $units   = [];

        foreach ($parsed->episodeNumbers as $episode) {
            $units[] = $this->repository->ensureUnit($itemId, $groupId, $episode);
        }

        return $units;
    }

    private function hasEpisodeMarker(ParsedRelease $parsed): bool
    {
        return $parsed->mediaType === MediaType::Series
            && ($parsed->episodeNumbers !== []
                || $parsed->absoluteNumber !== null
                || $parsed->airDate !== null
                || $parsed->fullSeason);
    }

    /** @param list<ScannedFile> $files */
    private function hasSeasonFolder(array $files): bool
    {
        foreach ($files as $file) {
            if ($this->seasonFromPath($file->relativePath) !== null) {
                return true;
            }
        }

        return false;
    }

    private function seasonFromPath(string $relativePath): ?int
    {
        $directory = dirname($relativePath);

        if ($directory === '.' || $directory === '') {
            return null;
        }

        foreach (array_reverse(explode('/', $directory)) as $segment) {
            if (preg_match('/^(?:staffel|season|series|saison|temporada)[-_. ]*(\d{1,3})$/i', $segment, $m) === 1) {
                return (int) $m[1];
            }

            if (preg_match('/^s(\d{1,3})$/i', $segment, $m) === 1) {
                return (int) $m[1];
            }

            if (preg_match('/^(?:specials?|extras)$/i', $segment) === 1) {
                return 0;
            }
        }

        return null;
    }

    /**
     * Der Ordnername liefert Titel und Jahr. Er wird bewusst als Film geparst,
     * auch wenn der Ordner eine Serie enthält: gesucht sind nur Titel und Jahr,
     * und dafür ist die Filmlogik die richtige, weil sie keine Staffel- oder
     * Folgenangabe erwartet.
     */
    private function parseFolderName(string $name, MediaType $type): ?ParsedRelease
    {
        $parsed = $this->parser->parse($name);

        if ($parsed === null) {
            return null;
        }

        if ($parsed->title === '') {
            return null;
        }

        return new ParsedRelease(
            originalTitle: $name,
            mediaType:     $type,
            title:         $parsed->title,
            cleanTitle:    $parsed->cleanTitle,
            year:          $parsed->year,
            releaseGroup:  $parsed->releaseGroup,
            quality:       $parsed->quality,
        );
    }

    /**
     * Bestimmt die Stufe der Dateien neu, fuer die der Scan WEBDL annahm.
     *
     * Bis 0.8.12 setzte der Scan bei einer Datei ohne Qualitaetsangabe im
     * Namen WEBDL mit der gemessenen Aufloesung. Damit stand eine Stufe fest,
     * und die Ableitung aus Ton und Bitrate kam nie mehr zum Zug: ein Remux
     * galt als WEBDL, und eine Aufwertungssuche haette ihn gegen ein
     * schlechteres Bluray-Release getauscht.
     *
     * Angefasst wird nur, was sicher geraten war: eine WEBDL-Stufe, gemessen,
     * und weder der urspruengliche Releasename noch der Dateiname noch der
     * Ordner nennen eine Qualitaet. Was ein Import aus einem Releasenamen
     * kennt, bleibt, wie es ist.
     */
    private function qualitaetNachpruefen(): void
    {
        $messung = new \App\Media\QualitaetAusMessung($this->database);
        $geraten = [\App\Domain\Quality::Webdl480p, \App\Domain\Quality::Webdl720p,
            \App\Domain\Quality::Webdl1080p, \App\Domain\Quality::Webdl2160p];
        $anzahl  = 0;

        foreach ($this->database->all(
            "SELECT f.id, f.relative_path, f.scene_name, f.quality_id, f.media_source, f.media_info,
                    i.path AS ordner
               FROM media_file f
               JOIN media_item i ON i.id = f.item_id
              WHERE f.media_source = 'ffprobe' AND f.media_info IS NOT NULL
                AND f.quality_id IN (" . implode(',', $geraten) . ')'
        ) as $datei) {
            $namen = [
                (string) ($datei['scene_name'] ?? ''),
                pathinfo(str_replace('\\', '/', (string) $datei['relative_path']), PATHINFO_FILENAME),
                basename(str_replace('\\', '/', (string) $datei['ordner'])),
            ];

            foreach ($namen as $name) {
                $qualitaet = $name === '' ? null : $this->parser->parse($name)?->quality;

                if ($qualitaet !== null && $qualitaet->qualityId !== 0) {
                    continue 2;
                }
            }

            $stufe = $messung->fuer($datei);

            if ($stufe > 0 && $stufe !== (int) $datei['quality_id']) {
                $this->database->update('media_file', ['quality_id' => $stufe], 'id = ?', [(int) $datei['id']]);
                $anzahl++;
            }
        }

        if ($anzahl > 0) {
            $this->logger->info(sprintf(
                '%d %s ohne Qualitätsangabe im Namen nach der Messung neu eingestuft.',
                $anzahl,
                $anzahl === 1 ? 'Datei' : 'Dateien'
            ));
        }
    }

    private function freeSpace(string $path): ?int
    {
        $free = @disk_free_space($path);

        return $free === false ? null : (int) $free;
    }
}
