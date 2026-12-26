<?php

declare(strict_types=1);

namespace App\Library;

/**
 * Durchläuft einen Ordnerbaum und liefert die Videodateien darin.
 *
 * Geprüft wird Glied für Glied am Pfad: jeder Ordner auf dem Weg zur Datei
 * wird mit den Namen verglichen, die für etwas anderes als den Film oder die
 * Folge selbst stehen.
 *
 * - Ablagen von Windows, NAS-Geräten und Plex: Papierkörbe, Vorschaubilder,
 *   optimierte Fassungen. Versteckte Ordner und Dateien (Punkt vorn) ebenso.
 * - Beiwerk nach den Plex-Regeln für lokale Extras («Local Files for
 *   Trailers and Extras»): Ordner wie «Trailers» oder «Featurettes»,
 *   Dateien mit «-trailer» oder «-featurette» am Namensende.
 * - Scheibenstrukturen: in BDMV und VIDEO_TS liegen Einzelteile einer
 *   Scheibe, kein Film, den sich einlesen ließe.
 * - Samples: klein und mit «sample» im Namen, oder viermal kleiner als die
 *   größte Videodatei desselben Laufs.
 */
final class FileScanner
{
    /**
     * Behälterformate für Filme und Folgen, die Plex und ffprobe lesen.
     * Abbilder (ISO, IMG), Wiedergabelisten und Verweisdateien fehlen mit
     * Absicht: sie lassen sich nicht wie ein Film einlesen.
     */
    private const VIDEO_ENDUNGEN = [
        'mkv', 'mk3d', 'mp4', 'm4v', 'mov', 'qt', 'avi', 'divx', 'wmv', 'asf',
        'ts', 'm2ts', 'mts', 'm2t', 'mpg', 'mpeg', 'mpe', 'm2v', 'vob', 'webm',
        'flv', 'f4v', 'ogv', 'ogm', '3gp', '3g2', 'wtv', 'dvr-ms', 'rm', 'rmvb',
    ];

    /** Ordner von Windows, NAS-Geräten und Plex, in denen nie ein Film liegt. */
    private const ABLAGEN = [
        '$recycle.bin', 'recycler', 'system volume information', 'lost+found',
        '#recycle', '@recycle', '@eadir', '@__thumb', 'plex versions',
    ];

    /** Beiwerk-Ordner der Plex-Regeln, dazu «Extras» und der Sample-Ordner eines Releases. */
    private const BEIWERK_ORDNER = [
        'behind the scenes', 'deleted scenes', 'featurettes', 'interviews', 'scenes',
        'shorts', 'trailers', 'other', 'extras', 'sample', 'samples',
    ];

    /** Namensenden für Beiwerk neben dem Film, ebenfalls nach den Plex-Regeln. */
    private const BEIWERK_ENDEN = [
        '-behindthescenes', '-deleted', '-featurette', '-interview', '-scene', '-short', '-trailer', '-other',
    ];

    /** Ordner, in denen die Teile einer Blu-ray oder DVD liegen. */
    private const SCHEIBEN = ['bdmv', 'video_ts', 'audio_ts', 'certificate'];

    /** Von Betriebssystemen angelegte Dateien. */
    private const SYSTEMDATEIEN = ['thumbs.db', 'desktop.ini'];

    /**
     * Kleine Dateien mit "sample" im Namen sind Vorschauschnipsel. Die Grenze
     * liegt bewusst großzügig, damit eine kurze echte Folge nicht wegfällt.
     */
    private const SAMPLE_MAX_BYTES = 200 * 1024 * 1024;

    /**
     * Videodateien unterhalb eines Ordners, rekursiv.
     *
     * @return list<ScannedFile>
     */
    public function videoFiles(string $directory, bool $skipExtras = true): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $found = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if (!$entry->isFile()) {
                continue;
            }

            $path     = $entry->getPathname();
            $relative = $this->relativeTo($directory, $path);
            $name     = $entry->getFilename();

            if (!$this->isVideo($name) || $this->istSystemdatei($name)) {
                continue;
            }

            $ordner = array_slice(explode('/', $relative), 0, -1);

            if ($this->liegtIn($ordner, self::ABLAGEN) || $this->liegtIn($ordner, self::SCHEIBEN)
                || $this->versteckt($ordner)) {
                continue;
            }

            if ($skipExtras && ($this->liegtIn($ordner, self::BEIWERK_ORDNER) || $this->istBeiwerk($name))) {
                continue;
            }

            $size = $entry->getSize();

            if ($this->looksLikeSample($name, $size)) {
                continue;
            }

            $found[] = new ScannedFile(
                path:         $path,
                relativePath: $relative,
                filename:     $name,
                size:         $size === false ? 0 : $size,
            );
        }

        $found = self::ohneGrosseSamples($found);

        usort($found, static fn (ScannedFile $a, ScannedFile $b): int => strcmp($a->relativePath, $b->relativePath));

        return $found;
    }

    /**
     * Die unmittelbaren Unterordner eines Wurzelordners. Jeder davon gilt als
     * ein Titel.
     *
     * @return list<string>
     */
    public function itemFolders(string $rootPath): array
    {
        if (!is_dir($rootPath)) {
            return [];
        }

        $folders = [];

        foreach (new \DirectoryIterator($rootPath) as $entry) {
            if ($entry->isDot() || !$entry->isDir()) {
                continue;
            }

            $name = $entry->getFilename();

            if ($this->versteckt([$name]) || $this->liegtIn([$name], self::ABLAGEN)) {
                continue;
            }

            $folders[] = $entry->getPathname();
        }

        sort($folders, SORT_NATURAL | SORT_FLAG_CASE);

        return $folders;
    }

    /**
     * Videodateien, die direkt im Wurzelordner liegen. Kommt bei Filmen ohne
     * eigenen Ordner vor.
     *
     * @return list<ScannedFile>
     */
    public function looseFiles(string $rootPath): array
    {
        if (!is_dir($rootPath)) {
            return [];
        }

        $found = [];

        foreach (new \DirectoryIterator($rootPath) as $entry) {
            if ($entry->isDot() || !$entry->isFile()) {
                continue;
            }

            $name = $entry->getFilename();

            if (!$this->isVideo($name) || $this->istSystemdatei($name)) {
                continue;
            }

            $size = $entry->getSize();

            if ($this->looksLikeSample($name, $size)) {
                continue;
            }

            $found[] = new ScannedFile(
                path:         $entry->getPathname(),
                relativePath: $name,
                filename:     $name,
                size:         $size === false ? 0 : $size,
            );
        }

        return $found;
    }

    public function isVideo(string $filename): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, self::VIDEO_ENDUNGEN, true);
    }

    /** Trägt der Name das Wort «sample» als eigenes Glied? */
    public static function heisstSample(string $filename): bool
    {
        $glieder = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($filename, 'UTF-8')) ?: [];

        return in_array('sample', $glieder, true);
    }

    /**
     * Grosse Samples: Die Grenze von 200 MB reicht fuer UHD nicht, dort sind
     * Vorschauen oft 300 MB und mehr. Liegt im selben Lauf eine mindestens
     * viermal groessere Videodatei, ist eine Datei mit «sample» im Namen
     * trotzdem ein Sample, auch im Unterordner «Sample» eines Releases. Ein
     * Lauf umfasst immer nur einen Download oder einen Eintragsordner; ein
     * Film, der wirklich «Sample» heisst, steht allein in seinem und bleibt.
     *
     * @param list<ScannedFile> $dateien
     * @return list<ScannedFile>
     */
    private static function ohneGrosseSamples(array $dateien): array
    {
        $groesste = 0;

        foreach ($dateien as $datei) {
            $groesste = max($groesste, $datei->size);
        }

        return array_values(array_filter(
            $dateien,
            static fn (ScannedFile $d): bool => !self::heisstSample($d->filename)
                || $groesste < 4 * max(1, $d->size)
        ));
    }

    private function looksLikeSample(string $filename, int|false $size): bool
    {
        if (!self::heisstSample($filename)) {
            return false;
        }

        return $size === false || $size < self::SAMPLE_MAX_BYTES;
    }

    /**
     * Endet der Name ohne Endung auf eines der Plex-Kennzeichen für Beiwerk?
     */
    private function istBeiwerk(string $filename): bool
    {
        $stamm = mb_strtolower(pathinfo($filename, PATHINFO_FILENAME), 'UTF-8');

        foreach (self::BEIWERK_ENDEN as $ende) {
            if (str_ends_with($stamm, $ende)) {
                return true;
            }
        }

        return false;
    }

    private function istSystemdatei(string $filename): bool
    {
        return str_starts_with($filename, '.') || in_array(mb_strtolower($filename, 'UTF-8'), self::SYSTEMDATEIEN, true);
    }

    /**
     * @param list<string> $ordner
     * @param list<string> $namen
     */
    private function liegtIn(array $ordner, array $namen): bool
    {
        foreach ($ordner as $o) {
            if (in_array(mb_strtolower($o, 'UTF-8'), $namen, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $ordner */
    private function versteckt(array $ordner): bool
    {
        foreach ($ordner as $o) {
            if (str_starts_with($o, '.')) {
                return true;
            }
        }

        return false;
    }

    private function relativeTo(string $base, string $path): string
    {
        $normalisedBase = rtrim(str_replace('\\', '/', $base), '/');
        $normalisedPath = str_replace('\\', '/', $path);

        return ltrim(substr($normalisedPath, strlen($normalisedBase)), '/');
    }
}
