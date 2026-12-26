<?php

declare(strict_types=1);

/**
 * Die Bremse gegen Kennwortraten.
 *
 * Im Heimnetz entbehrlich. Steht Foyer im offenen Netz, findet der erste
 * Scanner es innerhalb von Stunden.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Database;
use App\Web\Anmeldebremse;

$settings = require dirname(__DIR__) . '/config/config.php';
date_default_timezone_set('Europe/Berlin');

$database  = new Database($settings['db']);
$bestanden = 0;
$gescheitert = 0;

function pruefe(string $was, mixed $ist, mixed $soll, string $hinweis = ''): void
{
    global $bestanden, $gescheitert;

    if ($ist === $soll) {
        $bestanden++;
        printf("  %-56s ok%s\n", $was, $hinweis === '' ? '' : "  ($hinweis)");

        return;
    }

    $gescheitert++;
    printf("  %-56s FEHLGESCHLAGEN (erwartet %s, war %s)\n", $was,
        var_export($soll, true), var_export($ist, true));
}

$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$database->execute('DELETE FROM login_attempt');

$bremse = new Anmeldebremse($database);

echo "\n== Die ersten Versuche laufen ungebremst\n";

pruefe('Ohne Vorgeschichte keine Wartezeit', $bremse->wartezeit('konrad'), 0);

for ($i = 1; $i <= 4; $i++) {
    $bremse->merken('konrad', false);
}

// Wer sich vertippt, soll nichts merken.
pruefe('Vier Fehlversuche bleiben folgenlos', $bremse->wartezeit('konrad'), 0);

echo "\n== Danach wächst die Wartezeit\n";

$bremse->merken('konrad', false);
$erste = $bremse->wartezeit('konrad');

pruefe('Der fünfte löst eine Wartezeit aus', $erste > 0, true, $erste . ' Sekunden');

$bremse->merken('konrad', false);
$zweite = $bremse->wartezeit('konrad');

// Ohne Verdopplung koennte jemand alle zwei Sekunden neu anklopfen und kaeme
// auf dreissig Versuche je Minute.
pruefe('Und verdoppelt sich beim nächsten', $zweite > $erste, true, $zweite . ' Sekunden');

for ($i = 0; $i < 25; $i++) {
    $bremse->merken('konrad', false);
}

pruefe('Sie hat aber eine Obergrenze', $bremse->wartezeit('konrad') <= 900, true);

echo "\n== Gezählt wird nach Adresse und nach Name\n";

$database->execute('DELETE FROM login_attempt');

// Ohne die Adresse koennte jemand hundert Konten je einmal durchprobieren.
for ($i = 0; $i < 6; $i++) {
    $bremse->merken('konto' . $i, false);
}

pruefe('Ein neuer Name von derselben Adresse ist gebremst',
    $bremse->wartezeit('nochwer') > 0, true);

// Ohne den Namen koennte er ein Konto von hundert Adressen aus angehen.
$database->execute('DELETE FROM login_attempt');
$_SERVER['REMOTE_ADDR'] = '203.0.113.8';

for ($i = 0; $i < 6; $i++) {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . (10 + $i);
    (new Anmeldebremse($database))->merken('konrad', false);
}

$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
pruefe('Dasselbe Konto von neuer Adresse ebenfalls',
    (new Anmeldebremse($database))->wartezeit('konrad') > 0, true);

// Ein unbeteiligtes Konto von einer unbeteiligten Adresse darf frei sein.
pruefe('Ein unbeteiligtes Konto bleibt frei',
    (new Anmeldebremse($database))->wartezeit('jemand-anders'), 0);

echo "\n== Erfolgreiche Anmeldungen zählen nicht\n";

$database->execute('DELETE FROM login_attempt');
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$bremse = new Anmeldebremse($database);

for ($i = 0; $i < 10; $i++) {
    $bremse->merken('konrad', true);
}

pruefe('Zehn gelungene Anmeldungen bremsen nicht', $bremse->wartezeit('konrad'), 0);

echo "\n== Alte Versuche verfallen\n";

$database->execute('DELETE FROM login_attempt');

for ($i = 0; $i < 10; $i++) {
    $database->insert('login_attempt', [
        'ip' => inet_pton('203.0.113.7'), 'username' => 'konrad',
        'erfolgreich' => 0, 'versucht_am' => date('Y-m-d H:i:s', time() - 3600),
    ]);
}

pruefe('Eine Stunde alte Fehlversuche bremsen nicht mehr',
    $bremse->wartezeit('konrad'), 0);

$database->execute('DELETE FROM login_attempt');

echo "\n== Bei IPv6 zählt das Netz, nicht die einzelne Adresse\n";

// Ein Anschluss bekommt bei IPv6 mindestens ein /64. Wer fuer jeden Versuch
// eine andere Adresse daraus nimmt, war bis 0.8.18 jedes Mal ein neuer
// Absender, und es bremste nur noch der Benutzername.
for ($i = 0; $i < 6; $i++) {
    $_SERVER['REMOTE_ADDR'] = sprintf('2001:db8:aa:bb:%x:%x:%x:%x', $i + 1, 7 * $i + 3, 11 * $i, 99 - $i);
    (new Anmeldebremse($database))->merken('konto-v6-' . $i, false);
}

$_SERVER['REMOTE_ADDR'] = '2001:db8:aa:bb:ffff:ffff:ffff:1';
pruefe('Sechs Adressen aus einem /64 sind ein Absender',
    (new Anmeldebremse($database))->wartezeit('ein-siebtes-konto') > 0, true);

$_SERVER['REMOTE_ADDR'] = '2001:db8:aa:bc::1';
pruefe('Das Nachbarnetz ist ein anderer',
    (new Anmeldebremse($database))->wartezeit('ein-siebtes-konto'), 0);

pruefe('Gezählt wird unter den vorderen acht Bytes',
    bin2hex(Anmeldebremse::zaehladresse('2001:db8:aa:bb:1:2:3:4')), '20010db800aa00bb0000000000000000');
pruefe('IPv4 bleibt unverändert', bin2hex(Anmeldebremse::zaehladresse('203.0.113.7')), 'cb007107');
pruefe('IPv4 in IPv6-Schreibweise ist dieselbe Adresse',
    Anmeldebremse::zaehladresse('::ffff:203.0.113.7') === Anmeldebremse::zaehladresse('203.0.113.7'), true);
pruefe('Ein Zonenindex stört nicht',
    bin2hex(Anmeldebremse::zaehladresse('fe80::1%11')), 'fe800000000000000000000000000000');
pruefe('Unlesbares zählt als eine Adresse', bin2hex(Anmeldebremse::zaehladresse('keine Adresse')), '00000000');

echo "\n== Die Wartezeit übersteigt nie die verhängte\n";

// In der doppelten Stunde am Ende der Sommerzeit las PHP den letzten Versuch
// eine Stunde in die Zukunft; aus zwei Sekunden Wartezeit wurde eine Stunde.
$database->execute('DELETE FROM login_attempt');
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

for ($i = 0; $i < 5; $i++) {
    $database->insert('login_attempt', [
        'ip' => inet_pton('203.0.113.7'), 'username' => 'konrad',
        // Dem Wortlaut nach eine halbe Minute voraus, wie nach einer
        // zurueckgesprungenen Uhr.
        'erfolgreich' => 0, 'versucht_am' => date('Y-m-d H:i:s', time() + 30),
    ]);
}

pruefe('Ein Versuch «in der Zukunft» verlängert sie nicht',
    (new Anmeldebremse($database))->wartezeit('konrad') <= 2, true,
    (new Anmeldebremse($database))->wartezeit('konrad') . ' Sekunden');

$database->execute('DELETE FROM login_attempt');

printf("\n%d bestanden, %d fehlgeschlagen\n", $bestanden, $gescheitert);

exit($gescheitert === 0 ? 0 : 1);
