<?php

declare(strict_types=1);

/**
 * Prueft die Sitzungen: in app_session steht der Pruefwert des Kekses, nicht
 * der Keks; Sitzungen von vor 0.8.20 tragen bis zur Migration weiter, und die
 * Migration beendet sie. Dazu die Sitzungen gekoppelter Fernseher, deren Ende
 * mit jeder Benutzung nachrueckt.
 *
 * Aufruf: php tests/sitzung_test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Core\Migrator;
use App\Web\Auth;

$settings = require __DIR__ . '/../config/config.php';
$database = new Database($settings['db']);

$bestanden   = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        printf("  %-56s ok\n", $was);
        $bestanden++;

        return;
    }

    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
    $gescheitert++;
}

// Auth setzt Kekse; im Testlauf ist die Ausgabe da laengst gestartet.
set_error_handler(static fn (int $nr, string $text): bool => str_contains($text, 'headers already sent'));

$database->execute("DELETE FROM app_user WHERE username = 'sitzungstest'");
$benutzer = (int) $database->insert('app_user', [
    'username' => 'sitzungstest', 'display_name' => 'Sitzungstest', 'password_hash' => '-', 'role' => 'requester',
]);

$angemeldet = static function (string $keks) use ($database): ?int {
    $_COOKIE = ['foyer_session' => $keks];
    $user    = (new Auth($database))->user();

    return $user === null ? null : (int) $user['id'];
};
$zeilen = static fn (string $token): int
    => (int) $database->scalar('SELECT COUNT(*) FROM app_session WHERE token = ?', [$token]);

// --- 1  Pruefwert statt Keks ---------------------------------------------------

echo "\n== 1  In der Tabelle steht der Prüfwert, nicht der Keks\n";

$keks      = (new Auth($database))->startSession($benutzer);
$pruefwert = Auth::pruefwert($keks);

pruefe('Der Keks steht in keiner Zeile', $zeilen($keks), 0);
pruefe('Sein Prüfwert schon', $zeilen($pruefwert), 1);
pruefe('SHA-256, Base64', $pruefwert, base64_encode(hash('sha256', $keks, true)));
pruefe('44 Zeichen, der Keks hat 64', [strlen($pruefwert), strlen($keks)], [44, 64]);

pruefe('Mit dem Keks ist man angemeldet', $angemeldet($keks), $benutzer);
// So saehe es aus, wenn jemand die Werte aus einer Sicherung abschreibt.
pruefe('Mit dem Prüfwert nicht', $angemeldet($pruefwert), null);
pruefe('Auch nicht in Hex-Schreibweise', $angemeldet(hash('sha256', $keks)), null);

$anders = strtoupper($pruefwert) !== $pruefwert ? strtoupper($pruefwert) : strtolower($pruefwert);
pruefe('Die Spalte unterscheidet Groß- und Kleinschreibung', $zeilen($anders), 0);
pruefe('Sie vergleicht binär', (string) $database->scalar(
    "SELECT COLLATION_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_session' AND COLUMN_NAME = 'token'"), 'utf8mb4_bin');

foreach (['' => 'leer', 'abc' => 'zu kurz', str_repeat('g', 64) => 'ohne Hexziffern',
          str_repeat('a', 65) => 'zu lang'] as $falsch => $wie) {
    pruefe("Kein Keks: $wie", $angemeldet($falsch), null);
}

// --- 2  Die eigene Sitzung wiederfinden ----------------------------------------

echo "\n== 2  Kennwortwechsel und Abmelden finden die eigene Sitzung\n";

$_COOKIE = ['foyer_session' => $keks];
$auth    = new Auth($database);

// Der Kennwortwechsel loescht alle Sitzungen des Kontos ausser dieser. Mit
// dem Keks statt des Pruefwerts verschwaende auch die eigene.
pruefe('Das Sitzungsmerkmal ist der Prüfwert', $auth->sitzungsmerkmal(), $pruefwert);

$auth->logout();
pruefe('Abmelden löscht die Zeile', $zeilen($pruefwert), 0);
pruefe('Danach ist niemand angemeldet', $angemeldet($keks), null);

// --- 3  Sitzungen von vor 0.8.20 ----------------------------------------------

echo "\n== 3  Sitzungen von vor 0.8.20\n";

// So stand eine Sitzung bis 0.8.19 in der Tabelle: der Keks selbst.
$alt = bin2hex(random_bytes(32));
$database->insert('app_session', [
    'token' => $alt, 'user_id' => $benutzer, 'expires_at' => date('Y-m-d H:i:s', time() + 3600),
]);
$neu = (new Auth($database))->startSession($benutzer);
pruefe('Daneben eine neue', $angemeldet($neu), $benutzer);

// Das Update laeuft in zwei Anfragen; die zweite, das Nachziehen der
// Datenbank, laeuft schon mit dem neuen Code und braucht die alte Sitzung.
pruefe('Sie trägt bis zur Migration weiter', $angemeldet($alt), $benutzer);

$_COOKIE = ['foyer_session' => $alt];
pruefe('Ihr Merkmal ist der alte Wert', (new Auth($database))->sitzungsmerkmal(), $alt);

$migrator = new Migrator($database, __DIR__ . '/../db/migrations');
$skript   = new ReflectionMethod($migrator, 'runScript');
$datei    = (string) file_get_contents(__DIR__ . '/../db/migrations/041_sitzung_pruefwert.sql');

$skript->invoke($migrator, $datei, '041_sitzung_pruefwert.sql');

pruefe('Die Migration beendet die alte Sitzung', $angemeldet($alt), null);
pruefe('Und alle anderen', (int) $database->scalar('SELECT COUNT(*) FROM app_session'), 0);

$wiederholt = true;

try {
    $skript->invoke($migrator, $datei, '041_sitzung_pruefwert.sql');
} catch (\Throwable) {
    $wiederholt = false;
}

pruefe('Sie lässt sich wiederholen', $wiederholt, true);

$danach = (new Auth($database))->startSession($benutzer);
pruefe('Neue Sitzungen gehen danach wie gewohnt', $angemeldet($danach), $benutzer);

// --- 4  Gekoppelte Geraete -------------------------------------------------------

echo "\n== 4  Gekoppelte Geräte bleiben, solange sie benutzt werden\n";

$datei042 = (string) file_get_contents(__DIR__ . '/../db/migrations/042_fernseher.sql');
$wiederholt = true;

try {
    $skript->invoke($migrator, $datei042, '042_fernseher.sql');
    $skript->invoke($migrator, $datei042, '042_fernseher.sql');
} catch (\Throwable) {
    $wiederholt = false;
}

pruefe('Migration 042 lässt sich wiederholen', $wiederholt, true);

$geraet  = (new Auth($database))->startSession($benutzer, 'Fernseher (Tizen 3.0)');
$gpruef  = Auth::pruefwert($geraet);
$zeile   = static fn (string $pruefwert): array => (array) $database->one(
    'SELECT geraet, zuletzt IS NOT NULL AS benutzt, DATEDIFF(expires_at, NOW()) AS tage
       FROM app_session WHERE token = ?',
    [$pruefwert]
);

pruefe('Die Sitzung trägt den Gerätenamen', $zeile($gpruef)['geraet'] ?? null, 'Fernseher (Tizen 3.0)');
pruefe('Und den Zeitpunkt der Benutzung', (int) ($zeile($gpruef)['benutzt'] ?? 0), 1);
$gewoehnlich = $zeile(Auth::pruefwert($danach));
pruefe('Eine gewöhnliche Anmeldung trägt keinen',
    array_key_exists('geraet', $gewoehnlich) && $gewoehnlich['geraet'] === null, true);

$benutzen = static function (string $keks, bool $hinweis) use ($database): void {
    $_COOKIE = ['foyer_session' => $keks] + ($hinweis ? ['foyer_geraet' => '1'] : []);
    (new Auth($database))->user();
};
$altern = static fn (string $pruefwert, string $zuletzt) => $database->execute(
    "UPDATE app_session SET expires_at = NOW() + INTERVAL 1 DAY, zuletzt = $zuletzt WHERE token = ?",
    [$pruefwert]
);

$altern($gpruef, 'NOW() - INTERVAL 2 HOUR');
$benutzen($geraet, true);
pruefe('Benutzt, rückt das Ende dreißig Tage hinaus', (int) $zeile($gpruef)['tage'], 30);

$altern($gpruef, 'NOW() - INTERVAL 10 MINUTE');
$benutzen($geraet, true);
pruefe('Höchstens einmal in der Stunde', (int) $zeile($gpruef)['tage'], 1);

$altern($gpruef, 'NOW() - INTERVAL 2 HOUR');
$benutzen($geraet, false);
pruefe('Ohne den Hinweiskeks fragt niemand nach', (int) $zeile($gpruef)['tage'], 1);

$altern(Auth::pruefwert($danach), 'NULL');
$benutzen($danach, true);
pruefe('Eine gewöhnliche Sitzung rückt auch mit ihm nicht nach', (int) $zeile(Auth::pruefwert($danach))['tage'], 1);

pruefe('Der Gerätename aus der Kennung des Fernsehers',
    App\Web\Controller\FernseherController::geraetename(
        'Mozilla/5.0 (SMART-TV; LINUX; Tizen 3.0) AppleWebKit/538.1 (KHTML, like Gecko) Version/3.0 TV Safari/538.1'
    ), 'Fernseher (Tizen 3.0)');
pruefe('Ohne Tizen schlicht «Fernseher»',
    App\Web\Controller\FernseherController::geraetename('Mozilla/5.0 (X11; Linux x86_64)'), 'Fernseher');

$database->execute('DELETE FROM app_user WHERE id = ?', [$benutzer]);

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);
exit($gescheitert > 0 ? 1 : 0);
