<?php

declare(strict_types=1);

/**
 * Jeder feste SQL-Ausdruck muss sich vorbereiten lassen.
 *
 * MariaDB loest beim Vorbereiten Tabellen- und Spaltennamen auf. Ein Tippfehler
 * oder eine Spalte, die es nicht mehr gibt, faellt damit hier auf — und nicht
 * erst, wenn jemand die Seite aufruft.
 *
 * Der Anlass: «/bestand?sort=size» antwortete mit einer Fehlerseite. Die
 * Sortierung stand auf `size_on_disk`, einem Namen aus der Zeit, als die
 * Unterabfragen noch im SELECT standen. Beim Umbau auf Blaetterung sind sie
 * ausgezogen, das ORDER BY blieb stehen. Kein Test hat es gemerkt, weil kein
 * Test diese Sortierung aufrief — und die Oberflaechenpruefung sieht auf
 * Statuscodes, nicht auf jede Parameterkombination.
 *
 * Geprueft wird nur, was vollstaendig im Quelltext steht. Zusammengesetzte
 * Abfragen bleiben aussen vor: sie sind ohne ihre Bausteine kein gueltiges SQL,
 * und ein Test, der sie zu raten versucht, meldet mehr Falsches als Richtiges.
 *
 * Aufruf: php tests/sql_test.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$bestanden   = 0;
$gescheitert = 0;

$wurzel   = dirname(__DIR__);
$settings = require $wurzel . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$db = $settings['db'];
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $db['host'], $db['port'] ?? 3306, $db['name']),
    $db['user'],
    $db['password'],
    // Ohne Emulation geht die Abfrage wirklich an den Server, und der prueft
    // die Namen. Mit Emulation wuerde PDO sie nur entgegennehmen.
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

/** Ist das eine vollstaendige Abfrage oder nur ein Baustein? */
function vollstaendig(string $sql): bool
{
    $kopf = ltrim($sql);

    if (!preg_match('/^(SELECT|UPDATE|DELETE\s+FROM|INSERT\s+INTO|REPLACE\s+INTO)\s/i', $kopf)) {
        return false;
    }

    // Zusammengesetzte Abfragen enden mitten im Satz: «... WHERE x = » und der
    // Rest kommt aus einer Variablen.
    if (preg_match('/\b(WHERE|SET|VALUES|ORDER\s+BY|GROUP\s+BY|LIMIT|OFFSET|AND|OR|IN|JOIN|ON)\s*$/i', rtrim($sql))
        || preg_match('/[=,(<>+.-]\s*$/', rtrim($sql))
    ) {
        return false;
    }

    // Ein UPDATE ohne SET und ein SELECT ohne FROM sind entweder Bausteine
    // oder harmlose Ausdruecke; beides lohnt die Pruefung nicht.
    if (stripos($kopf, 'UPDATE') === 0 && !preg_match('/\bSET\b/i', $sql)) {
        return false;
    }

    return (bool) preg_match('/\b(FROM|SET|INTO)\b/i', $sql);
}

$dateien = [];
$lauf = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wurzel . '/src'));

foreach ($lauf as $datei) {
    if (str_ends_with($datei->getPathname(), '.php')) {
        $dateien[] = $datei->getPathname();
    }
}

sort($dateien);

$geprueft = 0;
$fehler   = [];

foreach ($dateien as $pfad) {
    foreach (token_get_all((string) file_get_contents($pfad)) as $teil) {
        if (!is_array($teil) || $teil[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }

        // Anfuehrungszeichen abstreifen und die uebliche Maskierung aufloesen.
        $sql = substr($teil[1], 1, -1);
        $sql = str_replace(["\\'", '\\"', '\\n', '\\t'], ["'", '"', "\n", "\t"], $sql);

        // Alles mit Variablen wird erst zur Laufzeit fertig.
        if (str_contains($sql, '$') || !vollstaendig($sql)) {
            continue;
        }

        // Die Probetabelle legt die Einrichtung selbst an und wieder ab.
        if (str_contains($sql, '_install_probe')) {
            continue;
        }

        $geprueft++;

        try {
            $pdo->prepare($sql);
        } catch (PDOException $ausnahme) {
            $fehler[] = sprintf(
                "%s:%d\n       %s\n       -> %s",
                str_replace($wurzel . '/', '', $pfad),
                $teil[2],
                preg_replace('/\s+/', ' ', substr($sql, 0, 100)),
                $ausnahme->getMessage()
            );
        }
    }
}

echo "\n== Feste SQL-Ausdrücke gegen das Schema\n";

if ($fehler === []) {
    printf("  %-58s ok  (%d geprüft)\n", 'Jeder Ausdruck lässt sich vorbereiten', $geprueft);
    $bestanden++;
} else {
    printf("  %-58s FEHLGESCHLAGEN (%d von %d)\n",
        'Jeder Ausdruck lässt sich vorbereiten', count($fehler), $geprueft);
    $gescheitert++;

    foreach ($fehler as $eintrag) {
        echo "     $eintrag\n";
    }
}

// Der Test taugt nur, solange er auch wirklich etwas ansieht. Faellt die
// Erkennung durch einen Umbau auseinander, prueft er stillschweigend nichts
// mehr und bleibt trotzdem gruen.
if ($geprueft >= 150) {
    printf("  %-58s ok\n", 'Und es sind genug, um etwas zu bedeuten');
    $bestanden++;
} else {
    printf("  %-58s FEHLGESCHLAGEN (nur %d gefunden)\n",
        'Und es sind genug, um etwas zu bedeuten', $geprueft);
    $gescheitert++;
}

// Gegenprobe: ein bewusst falscher Spaltenname muss auffallen. Ohne sie wäre
// nicht zu unterscheiden, ob alles stimmt oder ob die Prüfung nichts tut.
try {
    $pdo->prepare('SELECT gibtesnicht FROM media_item');
    printf("  %-58s FEHLGESCHLAGEN (wurde angenommen)\n", 'Ein falscher Spaltenname fällt auf');
    $gescheitert++;
} catch (PDOException) {
    printf("  %-58s ok\n", 'Ein falscher Spaltenname fällt auf');
    $bestanden++;
}

echo "\n";
printf("%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
