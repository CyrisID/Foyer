<?php

declare(strict_types=1);

/**
 * Prueft den Dateiscanner ohne Datenbank: welche Dateien werden aufgenommen,
 * welche als Beiwerk verworfen, und wie werden Staffelordner gelesen.
 *
 * Aufruf:  php tests\scan_test.php <Ordner>
 */

spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $path = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
require __DIR__ . '/doubles/ReleaseText.php';

use App\Domain\MediaType;
use App\Library\FileScanner;
use App\Parser\ReleaseParser;
use App\Testing\ReleaseText;

$root = $argv[1] ?? null;

if ($root === null || !is_dir($root)) {
    exit("Aufruf: php tests\\scan_test.php <Ordner>\n");
}

$scanner = new FileScanner();
$parser  = new ReleaseParser();

foreach ($scanner->itemFolders($root) as $folder) {
    $files = $scanner->videoFiles($folder);
    $all   = $scanner->videoFiles($folder, skipExtras: false);
    $extra = count($all) - count($files);

    printf(
        "\n%s  (%d Datei(en)%s)\n",
        basename($folder),
        count($files),
        $extra > 0 ? ", $extra als Beiwerk verworfen" : ''
    );

    foreach ($files as $file) {
        $parsed  = $parser->parse($file->nameWithoutExtension());
        $quality = $parsed?->quality;

        printf(
            "    %-52s %-6s %-14s %s\n",
            substr($file->relativePath, 0, 51),
            $parsed === null ? '?' : ($parsed->mediaType === MediaType::Movie ? 'Film' : 'Serie'),
            $quality === null ? '-' : $quality->source . '/' . ($quality->resolution ?: '?'),
            ReleaseText::von($parsed, 'nicht erkannt')
        );
    }
}

$loose = $scanner->looseFiles($root);

if ($loose !== []) {
    printf("\nDirekt im Wurzelordner (%d)\n", count($loose));
    foreach ($loose as $file) {
        printf("    %s\n", $file->filename);
    }
}
