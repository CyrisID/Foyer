<?php

declare(strict_types=1);

/**
 * Einrichtung im Browser.
 *
 * Bewusst ohne Twig und ohne Datenbankverbindung im Rumpf: dieser Assistent
 * muss auch dann noch etwas Verständliches anzeigen, wenn genau die Dinge
 * fehlen, die er einrichten soll.
 */

$root = dirname(__DIR__);

// Der Quelltext von GitHub enthält die Abhängigkeiten nicht, das fertige Paket
// schon. Hier läuft noch keine Klasse, deshalb steht die Seite für sich. Ohne
// Fehlerstatus: den nimmt IIS zum Anlass, statt der Seite seine eigene zu
// zeigen, und die Erklärung käme nie an.
if (!is_file($root . '/vendor/autoload.php')) {
    header('Content-Type: text/html; charset=utf-8');
    exit(<<<'SEITE'
        <!DOCTYPE html>
        <html lang="de">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Einrichtung – Foyer</title>
            <style>body { max-width: 38rem; margin: 3rem auto; padding: 0 1.2rem; font: 1rem/1.6 system-ui, sans-serif; }</style>
        </head>
        <body>
            <h1>Es fehlen Programmteile</h1>
            <p>Der Ordner <code>vendor</code> ist nicht da. Er steckt im fertigen Paket
               <code>foyer-….zip</code>, das auf GitHub unter
               <a href="https://github.com/CyrisID/Foyer/releases">Releases</a> liegt. Im Quelltext-Download
               («Source code») fehlt er.</p>
            <p>Lade das fertige Paket und entpacke es an dieselbe Stelle. Oder führe im Programmordner
               <code>composer install --no-dev</code> aus. Danach diese Seite neu laden.</p>
        </body>
        </html>
        SEITE);
}

require $root . '/vendor/autoload.php';

use App\Core\Version;
use App\Setup\Installer;
use App\Setup\Requirements;

$installer = new Installer($root);

if ($installer->isInstalled()) {
    header('Location: ./');
    exit;
}

// Steht schon eine Konfiguration, gelten ihre Zeitzone und ein dort
// eingetragener Pfad zu ffprobe auch hier.
$vorhanden = $installer->konfiguration();

if (($vorhanden['app']['timezone'] ?? '') !== '') {
    @date_default_timezone_set((string) $vorhanden['app']['timezone']);
}

$requirements = new Requirements($root, (string) ($vorhanden['paths']['ffprobe'] ?? ''));

// Steht schon eine Konfiguration, nimmt die Einrichtung Eingaben nur noch aus
// dem eigenen Netz an (siehe Installer::ausDemHeimnetz). Gezeigt wird weiter
// alles, gespeichert nichts, und die Meldung steht im Formular (auch hier
// ohne Fehlerstatus, wegen IIS). Hinter einem Proxy muss jede weitergereichte
// Adresse passen (siehe Anfrage::absenderAdressen).
$serveradresse = (string) ($_SERVER['LOCAL_ADDR'] ?? $_SERVER['SERVER_ADDR'] ?? '');

$vonAussen = $_SERVER['REQUEST_METHOD'] === 'POST'
    && is_file($root . '/config/config.php')
    && array_filter(
        \App\Web\Anfrage::absenderAdressen(),
        static fn (string $adresse): bool => !Installer::ausDemHeimnetz($adresse, $serveradresse)
    ) !== [];

// Ohne ausdrückliche Schrittangabe mit den Voraussetzungen beginnen. Sie
// stehen im Schrittbalken und sollen dann auch gezeigt werden, nicht nur im
// Fehlerfall.
$step = isset($_GET['step']) && is_string($_GET['step'])
    ? $installer->erlaubterSchritt($_GET['step'])
    : ($vorhanden !== [] ? $installer->currentStep() : Installer::STEP_REQUIREMENTS);
$error  = null;
$notice = null;

if (isset($_GET['migriert'])) {
    $notice = 'Das Schema steht, ' . (int) $_GET['migriert'] . ' Migrationen ausgeführt.';
}

// --- Eingaben verarbeiten -------------------------------------------------

if ($vonAussen) {
    $error = 'Nicht gespeichert: Die Einrichtung nimmt Eingaben nur aus dem eigenen Netz an. Öffne sie direkt '
        . 'auf dem Server über http://localhost/ oder im Heimnetz über dessen IP-Adresse.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        switch ($_POST['action'] ?? '') {
            case 'database':
                $settings = [
                    'host'     => trim((string) $_POST['host']),
                    'port'     => (int) $_POST['port'],
                    'name'     => trim((string) $_POST['name']),
                    'user'     => trim((string) $_POST['user']),
                    'password' => (string) $_POST['password'],
                ];

                $installer->testConnection($settings);
                $installer->writeConfig(
                    $settings,
                    (string) ($_POST['timezone'] ?: 'Europe/Berlin'),
                    (string) ($_POST['url_base'] ?? ''),
                    trim((string) ($_POST['instance_name'] ?? '')) ?: Version::DEFAULT_NAME
                );

                header('Location: ?step=schema');
                exit;

            case 'schema':
                $anzahl = count($installer->runMigrations());

                header('Location: ?step=' . $installer->currentStep() . '&migriert=' . $anzahl);
                exit;

            case 'admin':
                $installer->createAdmin(
                    trim((string) $_POST['username']),
                    (string) $_POST['password'],
                    trim((string) ($_POST['display_name'] ?? ''))
                );

                header('Location: ?step=media');
                exit;

            case 'ordner':
                // Nach dem Anlegen bleibt der Schritt stehen: fast jeder
                // braucht mindestens zwei Ordner, einen für Filme und einen
                // für Serien.
                $installer->addRootFolder(
                    (string) ($_POST['path'] ?? ''),
                    (string) ($_POST['media_type'] ?? 'both')
                );

                header('Location: ?step=media&angelegt=1');
                exit;

            case 'ordner-weg':
                $installer->removeRootFolder((int) ($_POST['id'] ?? 0));

                header('Location: ?step=media');
                exit;

            case 'media':
                // Überspringbar: wer nichts einträgt, holt es später in den
                // Einstellungen nach.
                $installer->saveMetadataProvider(
                    (string) ($_POST['metadata_provider'] ?? 'omdb'),
                    (string) ($_POST['metadata_key'] ?? '')
                );
                $installer->saveUmwandlung((string) ($_POST['umwandlung_aktiv'] ?? '') !== '');

                header('Location: ?step=worker');
                exit;

            case 'finish':
                $installer->finish();

                // Die Schlussseite kommt als Antwort hierauf. Mit einer
                // Umleitung griffe beim nächsten Aufruf schon die Sperre, und
                // niemand bekäme den Weg zum Assistenten zu sehen.
                $step = Installer::STEP_DONE;
                break;
        }
    } catch (\Throwable $failure) {
        // Zurück zu dem Formular, aus dem die Eingabe kam.
        $error  = $failure->getMessage();
        $notice = null;
        $step   = match ($_POST['action'] ?? '') {
            'database'                      => Installer::STEP_DATABASE,
            'schema'                        => Installer::STEP_SCHEMA,
            'admin'                         => Installer::STEP_ADMIN,
            'ordner', 'ordner-weg', 'media' => Installer::STEP_MEDIA,
            default                         => $step,
        };
    }
} elseif ($step === Installer::STEP_DATABASE && ($grund = $installer->verbindungsfehler()) !== null) {
    $error = "Die gespeicherte Verbindung zur Datenbank trägt nicht:\n$grund";
}

// Die ganze Liste nur im Schritt Prüfung: ohne Internet wartet die Netzprobe
// bis zu zwanzig Sekunden. Danach genügen die Pflichtpunkte.
$checks   = $step === Installer::STEP_REQUIREMENTS ? $requirements->check() : $requirements->pflicht();
$canStart = $step === Installer::STEP_DONE || $requirements->allMandatoryMet($checks);

if (!$canStart && $step !== Installer::STEP_REQUIREMENTS) {
    $step   = Installer::STEP_REQUIREMENTS;
    $checks = $requirements->check();
}

$steps = [
    Installer::STEP_REQUIREMENTS => 'Prüfung',
    Installer::STEP_DATABASE     => 'Datenbank',
    Installer::STEP_SCHEMA       => 'Schema',
    Installer::STEP_ADMIN        => 'Konto',
    Installer::STEP_MEDIA        => 'Medien',
    Installer::STEP_WORKER       => 'Dienst',
    Installer::STEP_DONE         => 'Fertig',
];

$rat = new \App\Setup\SetupAdvice($root, $requirements);

$e = static fn (?string $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Einrichtung – Foyer</title>
    <link rel="stylesheet" href="assets/app.css">
    <style>
        /* Die Einrichtung läuft vor der Anwendung und bringt deshalb die paar
           eigenen Regeln hier mit. Farben, Glas und Bänder kommen aus app.css. */
        body { display: grid; grid-template-columns: minmax(0, 760px); place-content: start center; padding: 3rem 1rem; }
        .setup { min-width: 0; }
        .setup__brand { width: 250px; margin: 0 0 .5rem -4px; animation: fy-f-ein .9s var(--gleiten) backwards; }
        .setup__sub { color: var(--muted); margin-bottom: 2rem; font-size: .9rem; animation: fy-auf .6s var(--gleiten) .2s backwards; }
        .befehl { background: var(--veil-2); border: 1px solid var(--line); border-radius: 10px;
            padding: .7rem .9rem; margin: .35rem 0 .2rem; overflow-x: auto; white-space: pre;
            font-family: var(--mono, monospace); font-size: .8rem; line-height: 1.6; }
        h3 { font-size: 1rem; margin: 1.8rem 0 .4rem; font-weight: 650; font-stretch: 115%; }
        .steps { display: flex; gap: 4px; margin-bottom: 2rem; flex-wrap: wrap; }
        /* Die Schritte als schräge Blätter wie die Bänder. Schräg steht nur die
           Fläche dahinter, die Schrift bleibt gerade. */
        .steps div { position: relative; z-index: 0; flex: 1 1 0; min-width: 0; padding: .36rem .3rem; text-align: center;
                     font-size: .66rem; letter-spacing: .08em; text-transform: uppercase; font-weight: 600;
                     white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: var(--dim); }
        .steps div::before { content: ''; position: absolute; inset: 0 4px; z-index: -1;
                     border: 1px solid var(--line-soft); border-radius: 7px; transform: skewX(-14deg); }
        .steps div[data-state="past"] { color: var(--text); }
        .steps div[data-state="past"]::before { border-color: var(--line); background: var(--veil);
                     box-shadow: inset 0 -2px 0 #01b0fd; }
        .steps div[data-state="current"] { color: var(--auf-akzent); }
        .steps div[data-state="current"]::before { border-color: transparent;
                     background: linear-gradient(90deg, #19f5fd, #01b0fd); box-shadow: 0 8px 22px -10px rgba(1, 176, 253, .8); }
        .panel { position: relative; padding: 1.6rem 1.7rem; border: 1px solid var(--glass-kante); border-radius: var(--radius-gross);
                 background: linear-gradient(180deg, var(--glass-2), var(--glass));
                 box-shadow: var(--schatten), var(--glanz); backdrop-filter: blur(20px) saturate(1.3);
                 animation: fy-auf .6s var(--gleiten) .1s backwards; }
        .panel h2 { margin: 0 0 .35rem; font-size: 1.35rem; font-weight: 760; font-stretch: 125%; letter-spacing: -.02em; color: var(--text-strong); }
        .panel p.lead { color: var(--muted); margin: 0 0 1.25rem; font-size: .9rem; }
        .row { display: grid; grid-template-columns: 190px 1fr; gap: .75rem; align-items: center;
               min-height: 0; margin: 0; padding: .45rem 0; border-radius: 0; border-bottom: 1px solid var(--line-soft); }
        .row:hover { background: none; }
        .row:last-of-type { border-bottom: 0; }
        .row label { color: var(--text-strong); font-weight: 600; font-size: .88rem; }
        .row .field { width: 100%; }
        .hint { grid-column: 2; color: var(--muted); font-size: .8rem; margin: .2rem 0 .4rem; }
        .msg { border: 1px solid var(--edge-err); border-radius: 14px;
               background: var(--tint-err); color: var(--err-text); padding: .75rem 1rem;
               margin-bottom: 1.25rem; white-space: pre-line; overflow-wrap: anywhere; font-size: .9rem; animation: fy-fallen .35s ease backwards; }
        .msg--ok { border-color: var(--edge-ok); background: var(--tint-ok); color: var(--ok-text); }
        .msg--ruhig { border-color: var(--line); background: var(--veil); color: var(--text); }
        .actions { margin-top: 1.5rem; display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; }
        /* align-items ist wichtig: ohne das dehnt der Flex-Kasten die Marke
           auf die volle Zeilenhoehe. Bei einer Zeile mit Hinweis darunter wird
           sie zweizeilig hoch, und der runde Rand macht daraus einen Kreis. */
        .check { display: flex; align-items: flex-start; justify-content: space-between;
                 gap: 1rem; padding: .5rem 0;
                 border-bottom: 1px solid var(--line-soft); font-size: .9rem; }
        .check .chip { flex: none; max-width: 60%; margin-top: .1rem; border-radius: 14px;
                 white-space: normal; overflow-wrap: anywhere; }
        .check:last-child { border-bottom: 0; }
        .check__hint { display: block; color: var(--muted); font-size: .8rem; margin-top: .15rem; overflow-wrap: anywhere; }
        /* Am Telefon: Beschriftung über dem Feld, und im Schrittbalken nur der
           Name des laufenden Schritts. Sieben gekürzte Wörter las niemand. */
        @media (max-width: 640px) {
            body { padding: 1.6rem .8rem; }
            .panel { padding: 1.25rem 1.1rem; }
            .row { grid-template-columns: minmax(0, 1fr); gap: .3rem; }
            .hint { grid-column: 1; }
            .steps { flex-wrap: nowrap; }
            .steps div:not([data-state="current"]) { flex: 0 1 30px; color: transparent; text-overflow: clip; }
        }
    </style>
</head>
<body>
<div class="setup">
    <div class="setup__brand">
        <img class="logo--dark" src="assets/logo.webp" alt="Foyer Media Server">
        <img class="logo--light" src="assets/logo-light.png" alt="Foyer Media Server">
    </div>
    <div class="setup__sub">Einrichtung, Version <?= $e(Version::APP) ?></div>

    <div class="steps">
        <?php $reached = true; foreach ($steps as $key => $label):
            $state = $key === $step ? 'current' : ($reached ? 'past' : 'future');
            if ($key === $step) { $reached = false; } ?>
            <div data-state="<?= $state ?>"><?= $e($label) ?></div>
        <?php endforeach; ?>
    </div>

    <?php if ($error !== null): ?>
        <div class="msg"><?= $e($error) ?></div>
    <?php elseif ($notice !== null): ?>
        <div class="msg msg--ok"><?= $e($notice) ?></div>
    <?php endif; ?>

    <div class="panel">
    <?php if ($step === Installer::STEP_REQUIREMENTS || !$canStart): ?>
        <h2>Voraussetzungen</h2>
        <p class="lead">Was hier fehlt, würde später als schwer deutbarer Fehler auftauchen.</p>

        <?php foreach ($checks as $check): ?>
            <div class="check">
                <span>
                    <?= $e($check->label) ?>
                    <?php if ($check->hint !== ''): ?>
                        <span class="check__hint"><?= $e($check->hint) ?></span>
                    <?php endif; ?>
                </span>
                <span class="chip <?= $check->met ? 'chip--ok' : ($check->mandatory ? 'chip--err' : 'chip--warn') ?>">
                    <?= $e($check->found) ?>
                </span>
            </div>
        <?php endforeach; ?>

        <div class="check" id="probe">
            <span>
                Probe der Umschreibung
                <span class="check__hint" id="probe-text">wird geprüft …</span>
            </span>
            <span class="chip" id="probe-marke">läuft</span>
        </div>

        <script>
        // Die Umschreibung laesst sich von PHP aus nicht zuverlaessig
        // feststellen. Hier wird sie tatsaechlich ausprobiert: eine Adresse
        // ohne Datei dahinter. Greift die Umschreibung, landet sie bei Foyer;
        // greift sie nicht, antwortet IIS mit seiner eigenen 404-Seite.
        (async () => {
            const text  = document.getElementById('probe-text');
            const marke = document.getElementById('probe-marke');
            const setze = (ok, wort, satz) => {
                marke.textContent = wort;
                marke.className = 'chip ' + (ok ? 'chip--ok' : 'chip--err');
                text.textContent = satz;
            };

            try {
                const pfad = location.pathname.replace(/install\.php$/, '') + 'foyer-probe-' + Date.now();
                const antwort = await fetch(pfad, { redirect: 'manual' });
                const rumpf = antwort.type === 'opaqueredirect' ? '' : await antwort.text();

                if (antwort.type === 'opaqueredirect' || antwort.status === 302 || rumpf.includes('Foyer')) {
                    setze(true, 'greift', 'Eine Adresse ohne Datei dahinter landet bei Foyer, so soll es sein.');
                } else if (antwort.status === 404) {
                    setze(false, 'greift nicht',
                        'IIS antwortet mit 404 statt an Foyer weiterzureichen. Entweder fehlt das Modul '
                        + 'URL Rewrite, oder die Site zeigt nicht auf den Ordner public.');
                } else {
                    setze(false, 'unklar', 'Unerwartete Antwort: HTTP ' + antwort.status + '.');
                }
            } catch (fehler) {
                setze(false, 'unklar', 'Die Probe liess sich nicht ausführen: ' + fehler.message);
            }
        })();
        </script>

        <div class="actions">
            <?php if ($canStart): ?>
                <a class="btn btn--primary" href="?step=database">Weiter zur Datenbank</a>
            <?php else: ?>
                <button class="btn btn--primary" disabled>Weiter zur Datenbank</button>
                <span class="muted" style="font-size:.85rem">Behebe zuerst die rot markierten Punkte.</span>
            <?php endif; ?>
            <a class="btn" href="?step=requirements">Erneut prüfen</a>
        </div>

    <?php elseif ($step === Installer::STEP_DATABASE): ?>
        <h2>Datenbank</h2>
        <p class="lead">Die Datenbank muss bereits angelegt sein, die Tabellen erzeugt der nächste Schritt.</p>

        <form method="post">
            <input type="hidden" name="action" value="database">
            <div class="row"><label for="instance_name">Name der Instanz</label>
                <input class="field" id="instance_name" name="instance_name"
                       value="<?= $e($_POST['instance_name'] ?? $installer->instanzname()) ?>"></div>
            <div class="hint">So heißt dein Server in der Oberfläche und in Benachrichtigungen. Jederzeit änderbar.</div>

            <div class="row"><label for="host">Server</label>
                <input class="field" id="host" name="host" value="<?= $e($_POST['host'] ?? $vorhanden['db']['host'] ?? '127.0.0.1') ?>" required></div>
            <div class="row"><label for="port">Port</label>
                <input class="field" id="port" name="port" type="number" value="<?= $e((string) ($_POST['port'] ?? $vorhanden['db']['port'] ?? '3306')) ?>" required></div>
            <div class="row"><label for="name">Datenbank</label>
                <input class="field" id="name" name="name" value="<?= $e($_POST['name'] ?? $vorhanden['db']['name'] ?? 'foyer') ?>" required></div>
            <div class="row"><label for="user">Benutzer</label>
                <input class="field" id="user" name="user" value="<?= $e($_POST['user'] ?? $vorhanden['db']['user'] ?? 'foyer') ?>" required></div>
            <div class="row"><label for="password">Kennwort</label>
                <input class="field" id="password" name="password" type="password"></div>
            <div class="row"><label for="timezone">Zeitzone</label>
                <input class="field" id="timezone" name="timezone" value="<?= $e($_POST['timezone'] ?? $vorhanden['app']['timezone'] ?? 'Europe/Berlin') ?>"></div>
            <div class="row"><label for="url_base">Unterverzeichnis</label>
                <input class="field" id="url_base" name="url_base" value="<?= $e($_POST['url_base'] ?? $vorhanden['app']['url_base'] ?? Installer::unterverzeichnis(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '')))) ?>" placeholder="leer lassen, wenn eigene Site"></div>
            <div class="hint">Nur nötig, wenn Foyer nicht in der Wurzel der Site liegt, etwa /foyer. Wird erkannt.</div>

            <div class="actions">
                <button class="btn btn--primary" type="submit">Verbindung prüfen und speichern</button>
            </div>
        </form>

    <?php elseif ($step === Installer::STEP_SCHEMA): ?>
        <h2>Schema anlegen</h2>
        <p class="lead">Es laufen dieselben Migrationen, die später auch jedes Update ausführt.</p>

        <form method="post">
            <input type="hidden" name="action" value="schema">
            <div class="actions">
                <button class="btn btn--primary" type="submit">Migrationen ausführen</button>
            </div>
        </form>

    <?php elseif ($step === Installer::STEP_ADMIN): ?>
        <h2>Administrator anlegen</h2>
        <p class="lead">Dieses Konto darf alles: Einstellungen ändern, Anträge freigeben, Nutzer verwalten.</p>

        <form method="post">
            <input type="hidden" name="action" value="admin">
            <div class="row"><label for="username">Benutzername</label>
                <input class="field" id="username" name="username" required autocomplete="username" autocapitalize="none"
                       spellcheck="false" value="<?= $e($_POST['username'] ?? '') ?>"></div>
            <div class="hint">3 bis 64 Zeichen: Buchstaben ohne Umlaute, Ziffern, Punkt, Strich und Unterstrich.</div>
            <div class="row"><label for="display_name">Anzeigename</label>
                <input class="field" id="display_name" name="display_name" value="<?= $e($_POST['display_name'] ?? '') ?>"></div>
            <div class="row"><label for="pw">Kennwort</label>
                <input class="field" id="pw" name="password" type="password" required minlength="10" autocomplete="new-password"></div>
            <div class="hint">Mindestens zehn Zeichen.</div>

            <div class="actions">
                <button class="btn btn--primary" type="submit">Konto anlegen</button>
            </div>
        </form>

    <?php elseif ($step === Installer::STEP_MEDIA): ?>
        <?php $ordner = $installer->rootFolders(); ?>
        <h2>Medien und Metadaten</h2>
        <p class="lead">Beides lässt sich überspringen und später in den Einstellungen nachholen.</p>

        <?php $probe = null; try { $probe = $rat->zeitprobe($installer->database()); } catch (\Throwable) {} ?>
        <?php if ($probe !== null): ?>
            <div class="<?= $probe['stimmt'] ? 'msg msg--ok' : 'msg' ?>"><strong>Uhrenprobe.</strong> <?=
                $e("PHP sagt {$probe['php']}, die Datenbank sagt {$probe['datenbank']}. " . ($probe['stimmt']
                    ? 'Beide stimmen überein, so soll es sein.'
                    : 'Sie weichen um ' . (int) $probe['abweichung'] . ' Sekunden voneinander ab. '
                      . 'Damit hält der Zeitplaner seine Aufgaben für gerade erst gelaufen und rührt sich nicht.'))
            ?></div>
        <?php endif; ?>

        <h3>Wurzelordner</h3>

        <?php if ($ordner === []): ?>
            <p class="hint" style="grid-column:auto">Noch keiner. Meist braucht man zwei: einen für
               Filme und einen für Serien.</p>
        <?php else: ?>
            <?php foreach ($ordner as $eintrag): ?>
                <div class="check">
                    <span>
                        <span class="release"><?= $e($eintrag['path']) ?></span>
                        <span class="check__hint"><?= $e([
                            'movie'  => 'für Filme',
                            'series' => 'für Serien',
                            'both'   => 'für Filme und Serien',
                        ][$eintrag['media_type']] ?? '') ?></span>
                    </span>
                    <form method="post" style="display:inline">
                        <input type="hidden" name="action" value="ordner-weg">
                        <input type="hidden" name="id" value="<?= (int) $eintrag['id'] ?>">
                        <button class="btn" type="submit"
                                style="padding:.2rem .7rem;font-size:.8rem">Entfernen</button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>

        <form method="post" style="margin-top:1.25rem">
            <input type="hidden" name="action" value="ordner">

            <div class="row"><label for="path">Ordner hinzufügen</label>
                <input class="field" id="path" name="path" required value="<?= $e($_POST['path'] ?? '') ?>"
                       placeholder="<?= $rat->istWindows() ? 'D:\Medien\Filme' : '/srv/medien/filme' ?>"></div>
            <div class="hint">Muss vorhanden und für den Anwendungspool beschreibbar sein.</div>

            <div class="row"><label for="media_type">Für</label>
                <select class="field" id="media_type" name="media_type">
                    <option value="movie">nur Filme</option>
                    <option value="series">nur Serien</option>
                    <option value="both">Filme und Serien</option>
                </select></div>

            <div class="actions">
                <button class="btn" type="submit">Ordner hinzufügen</button>
            </div>
        </form>

        <h3>Metadaten</h3>

        <form method="post">
            <input type="hidden" name="action" value="media">

            <div class="row"><label for="quelle">Metadaten von</label>
                <select class="field" id="quelle" name="metadata_provider">
                    <option value="omdb">OMDb</option>
                    <option value="tmdb">TMDB</option>
                    <option value="plex">Plex</option>
                </select></div>
            <div class="hint">
                <strong>OMDb:</strong> kostenloser Schlüssel, 1.000 Abfragen am Tag, Beschreibungen
                nur auf Englisch, zu einzelnen Folgen kein Text. Schlüssel auf omdbapi.com.<br>
                <strong>TMDB:</strong> kostenlos für private Nutzung, deutsche Beschreibungen,
                vollständige Folgenlisten. Schlüssel auf themoviedb.org.<br>
                <strong>Plex:</strong> kein weiteres Konto und kein Kontingent, dafür muss die
                Plex-Anbindung eingerichtet sein. Das Feld Schlüssel bleibt dann leer.<br>
                Alles lässt sich später ändern, auch getrennt für Filme und Serien.
            </div>

            <div class="row"><label for="schluessel">Schlüssel</label>
                <input class="field" id="schluessel" name="metadata_key" autocomplete="off"></div>
            <div class="hint">Ohne Schlüssel gibt es weder Beschreibungen noch Folgenlisten, und
                damit auch keine gezielte Suche. Lässt sich überspringen.</div>

            <h3>Dolby Vision</h3>

            <label class="switch">
                <input type="checkbox" name="umwandlung_aktiv" value="1"<?= $installer->umwandlungAn() ? ' checked' : '' ?>>
                <span class="switch__track" aria-hidden="true"><span class="switch__knob"></span></span>
                <span>
                    <strong>Dolby Vision 5 umwandeln</strong>
                    <span class="dim">nur einschalten, wenn dein Fernseher kein Dolby Vision kann</span>
                </span>
            </label>
            <div class="hint">Ein Fernseher ohne Dolby Vision zeigt Dateien mit Profil 5 grün und violett.
                Eingeschaltet rechnet Foyer sie nach dem Import nach HDR10 um und hebt das Original
                <?= \App\Media\Umwandlung::AUFBEWAHREN_TAGE ?> Tage auf. Dafür muss ffmpeg neben ffprobe liegen.
                Lässt sich später unter Einstellungen, Umwandlung ändern.</div>

            <div class="actions">
                <button class="btn btn--primary" type="submit">Weiter zum Dienst</button>
            </div>
        </form>

    <?php elseif ($step === Installer::STEP_WORKER): ?>
        <?php
            $zustand = ['laeuft' => false, 'meldung' => ''];
            try { $zustand = $rat->workerZustand($installer->database()); } catch (\Throwable) {}
            $instanz = $installer->instanzname();
        ?>
        <h2>Der Hintergrunddienst</h2>
        <p class="lead">Ohne ihn bleibt Foyer passiv: nichts wird abgerufen, nichts importiert.</p>

        <div class="msg <?= $zustand['laeuft'] ? 'msg--ok' : 'msg--ruhig' ?>"><strong><?=
            $zustand['laeuft'] ? 'Der Dienst läuft.' : 'Der Dienst läuft noch nicht.'
        ?></strong> <?= $e($zustand['meldung']) ?></div>

        <p>Foyer richtet ihn nicht selbst ein, und das mit Absicht: einen Dienst anzulegen braucht
           Verwalterrechte, die der Anwendungspool des Webservers gar nicht haben soll. Die Pfade
           unten sind auf diesem Server ermittelt, die Befehle also einsatzbereit.</p>

        <?php if ($rat->istWindows()): ?>
            <h3>Mit NSSM</h3>
            <p class="hint">Empfohlen. NSSM (nssm.cc) hält den Prozess am Leben und startet ihn nach einem
               Absturz neu. Öffne eine Eingabeaufforderung als Administrator, wechsle mit cd in den
               Ordner, in dem nssm.exe liegt, und führe die Befehle dort aus.</p>

            <?php foreach ($rat->dienstBefehle() as $schritt): ?>
                <div class="row" style="display:block">
                    <label><?= $e($schritt['titel']) ?></label>
                    <pre class="befehl"><?= $e($schritt['befehl']) ?></pre>
                    <div class="hint"><?= $e($schritt['erklaerung']) ?></div>
                </div>
            <?php endforeach; ?>

            <h3>Ohne Zusatzsoftware</h3>
            <p class="hint">Die Aufgabenplanung ruft den Worker minütlich auf; er arbeitet die
               Warteschlange einmal ab und beendet sich. Träger und weniger robust, aber es
               braucht nichts weiter.</p>
            <pre class="befehl"><?= $e($rat->aufgabenplanungBefehl($instanz)) ?></pre>
        <?php else: ?>
            <h3>Als systemd-Einheit</h3>
            <p class="hint">Nach <code>/etc/systemd/system/foyer-worker.service</code>, dann
               <code>systemctl enable --now foyer-worker</code>.</p>
            <pre class="befehl"><?= $e($rat->systemdEinheit($instanz)) ?></pre>
        <?php endif; ?>

        <div class="actions">
            <a class="btn" href="?step=worker">Erneut prüfen</a>
            <form method="post" style="display:inline">
                <input type="hidden" name="action" value="finish">
                <button class="btn btn--primary" type="submit">Einrichtung abschließen</button>
            </form>
        </div>
        <div class="hint" style="margin-top:.8rem">Der Dienst lässt sich auch später einrichten. Die Systemseite zeigt
            jederzeit, ob er tätig ist.</div>

    <?php else: ?>
        <h2>Fertig</h2>
        <p class="lead">Die Einrichtung ist abgeschlossen und gegen erneuten Aufruf gesperrt.</p>

        <?php
            $zustand = ['laeuft' => false, 'meldung' => ''];
            try { $zustand = $rat->workerZustand($installer->database()); } catch (\Throwable) {}
        ?>
        <p><?= $zustand['laeuft']
            ? 'Der Hintergrunddienst arbeitet. Foyer ist einsatzbereit.'
            : 'Der Hintergrunddienst läuft noch nicht. Ohne ihn bleibt Foyer passiv; '
              . 'die Systemseite zeigt jederzeit, ob er tätig ist.' ?></p>

        <p>Es fehlen noch ein Indexer und ein Download-Client. Der Assistent bindet beide an und
           prüft dabei, ob die Verbindung später auch trägt. Melde dich dafür mit dem Konto an,
           das du gerade angelegt hast.</p>

        <div class="actions">
            <a class="btn btn--primary" href="./assistent">Weiter zum Assistenten</a>
        </div>
    <?php endif; ?>
    </div>
</div>
</body>
</html>
