<?php

declare(strict_types=1);

namespace App\Task;

use App\Task\Handler\BackupDatabaseTask;
use App\Task\Handler\CheckDownloadsTask;
use App\Task\Handler\ConvertVideosTask;
use App\Task\Handler\GrabReleaseTask;
use App\Task\Handler\CheckHealthTask;
use App\Task\Handler\CheckLanguagesTask;
use App\Task\Handler\HousekeepingTask;
use App\Task\Handler\RefreshMediaInfoTask;
use App\Task\Handler\PlexWatchlistTask;
use App\Task\Handler\ProcessImportsTask;
use App\Task\Handler\RefreshMetadataTask;
use App\Task\Handler\ReleasePendingTask;
use App\Task\Handler\RssSyncTask;
use App\Task\Handler\ScanLibraryTask;
use App\Task\Handler\UpcomingReleasesTask;
use App\Task\Handler\SearchUpgradesTask;
use App\Task\Handler\SearchWantedTask;

/**
 * Die eine Stelle, an der steht, welche Aufgaben es gibt.
 *
 * Der Worker fuehrt sie aus, der Scheduler reiht nur diese ein, und die
 * Systemseite bietet auch nur fuer sie einen Knopf an. Stuenden die Namen an
 * drei Stellen, wuerde die Oberflaeche irgendwann Aufgaben anbieten, die es
 * nicht gibt.
 */
final class Registry
{
    /** @var array<string, class-string<TaskInterface>> */
    public const TASKS = [
        'ScanLibrary'     => ScanLibraryTask::class,
        'RefreshMetadata' => RefreshMetadataTask::class,
        'RssSync'         => RssSyncTask::class,
        'SearchWanted'    => SearchWantedTask::class,
        'SearchUpgrades'  => SearchUpgradesTask::class,
        'ReleasePending'  => ReleasePendingTask::class,
        'CheckDownloads'  => CheckDownloadsTask::class,
        'ProcessImports'  => ProcessImportsTask::class,
        'GrabRelease'     => GrabReleaseTask::class,
        'PlexWatchlist'   => PlexWatchlistTask::class,
        'CheckHealth'     => CheckHealthTask::class,
        'CheckLanguages'  => CheckLanguagesTask::class,
        'RefreshMediaInfo' => RefreshMediaInfoTask::class,
        'ConvertVideos'   => ConvertVideosTask::class,
        'UpcomingReleases' => UpcomingReleasesTask::class,
        'Housekeeping'    => HousekeepingTask::class,
        'BackupDatabase'  => BackupDatabaseTask::class,
    ];

    /**
     * Die drei Gruppen, in denen die Systemseite die Aufgaben zeigt.
     *
     * Die Namen sind bewusst die aus der Seitenleiste: wer dort «Zulauf» und
     * «Bibliothek» gelernt hat, findet sich hier ohne Nachdenken zurecht. Die
     * dritte heisst nicht «Verwaltung» wie im Menue — dort stecken
     * Einstellungen und Benutzer dahinter, hier geht es um etwas anderes.
     *
     * @var array<string, array{0:string, 1:string}>
     */
    public const GRUPPEN = [
        'zulauf' => [
            'Zulauf',
            'Alles, was Neues hereinholt — vom Fund beim Indexer bis zur fertigen Datei.',
        ],
        'bibliothek' => [
            'Bibliothek',
            'Was schon da ist: Ordner lesen, Angaben aktuell halten.',
        ],
        'wartung' => [
            'Wartung',
            'Läuft von selbst und fällt nur auf, wenn es fehlt.',
        ],
    ];

    /**
     * Klarname und Gruppe je Aufgabe.
     *
     * Steht hier und nicht in der Vorlage: die Zuordnung gehoert zur Aufgabe,
     * nicht zu ihrer Darstellung. Zwei Listen an zwei Orten laufen
     * erfahrungsgemaess auseinander — die Uebersetzungstabelle in der Vorlage
     * hatte prompt einen Eintrag, zu dem die Seite nie eine Zeile zeigte.
     *
     * Gruppe null heisst: die Aufgabe braucht Parameter und laesst sich nicht
     * sinnvoll von Hand anstossen. Sie gehoert deshalb nicht in die Uebersicht.
     *
     * @var array<string, array{0:string, 1:?string}>
     */
    public const UEBERSICHT = [
        'CheckDownloads'   => ['Downloads abgleichen',       'zulauf'],
        'ProcessImports'   => ['Importieren',                'zulauf'],
        'ReleasePending'   => ['Zurückgehaltenes freigeben', 'zulauf'],
        'RssSync'          => ['RSS abrufen',                'zulauf'],
        'PlexWatchlist'    => ['Plex-Merkliste',             'zulauf'],
        'SearchWanted'     => ['Fehlendes suchen',           'zulauf'],
        'SearchUpgrades'   => ['Aufwertungen suchen',        'zulauf'],
        'ScanLibrary'      => ['Ordner einlesen',            'bibliothek'],
        'RefreshMetadata'  => ['Metadaten auffrischen',      'bibliothek'],
        'RefreshMediaInfo' => ['Medienangaben auffrischen',  'bibliothek'],
        'ConvertVideos'    => ['Umwandeln und aufräumen',    'bibliothek'],
        'UpcomingReleases' => ['Kalendertermine holen',      'bibliothek'],
        'CheckHealth'      => ['Zustand prüfen',             'wartung'],
        'CheckLanguages'   => ['Sprachen prüfen',            'wartung'],
        'Housekeeping'     => ['Aufräumen',                  'wartung'],
        'BackupDatabase'   => ['Datenbank sichern',          'wartung'],
        'GrabRelease'      => ['Release holen',              null],
    ];

    /**
     * Aufgaben, die von Hand angestossen werden duerfen. Alles Uebrige laeuft
     * ausschliesslich nach Zeitplan.
     *
     * @return list<string>
     */
    public static function manuell(): array
    {
        return array_keys(self::TASKS);
    }

    /**
     * Was die Systemseite zeigt: je Aufgabe Klarname und Gruppe, gruppiert.
     *
     * Gebaut wird die Liste aus der Registry, **nicht** aus scheduled_task.
     * Genau daran ist «Medienangaben auffrischen» gescheitert: sie hat keinen
     * Zeitplan, stand deshalb nicht in der Tabelle und tauchte auf der Seite
     * nie auf — obwohl es sie gab und der Knopf funktioniert haette.
     *
     * @return array<string, array{titel:string, erklaerung:string, aufgaben:list<string>}>
     */
    public static function uebersicht(): array
    {
        $gruppen = [];

        foreach (self::GRUPPEN as $schluessel => [$titel, $erklaerung]) {
            $gruppen[$schluessel] = ['titel' => $titel, 'erklaerung' => $erklaerung, 'aufgaben' => []];
        }

        foreach (self::UEBERSICHT as $name => [, $gruppe]) {
            if ($gruppe !== null && isset(self::TASKS[$name], $gruppen[$gruppe])) {
                $gruppen[$gruppe]['aufgaben'][] = $name;
            }
        }

        return $gruppen;
    }

    /** Der Klarname, sonst der technische Name. */
    public static function klarname(string $name): string
    {
        return self::UEBERSICHT[$name][0] ?? $name;
    }

    public static function kennt(string $name): bool
    {
        return isset(self::TASKS[$name]);
    }
}
