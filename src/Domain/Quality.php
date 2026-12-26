<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Eigener ID-Raum: die Zahlen sind Kennungen dieser Anwendung und haben
 * ausserhalb keine Bedeutung. Die Rangfolge steht in der Tabelle
 * quality_definition, nicht in der ID.
 */
final class Quality
{
    public const Unknown      = 0;
    public const Sdtv         = 1;
    public const Webrip480p   = 2;
    public const Webdl480p    = 3;
    public const Dvd          = 4;
    public const DvdR         = 5;
    public const Bluray480p   = 6;
    public const Bluray576p   = 7;
    public const Hdtv720p     = 8;
    public const Webrip720p   = 9;
    public const Webdl720p    = 10;
    public const Bluray720p   = 11;
    public const Hdtv1080p    = 12;
    public const Webrip1080p  = 13;
    public const Webdl1080p   = 14;
    public const Bluray1080p  = 15;
    public const Remux1080p   = 16;
    public const Hdtv2160p    = 17;
    public const Webrip2160p  = 18;
    public const Webdl2160p   = 19;
    public const Bluray2160p  = 20;
    public const Remux2160p   = 21;
    public const RawHd        = 22;
    public const BrDisk       = 23;
    public const Hdtv480p     = 24;
    public const Workprint    = 30;
    public const Cam          = 31;
    public const Telesync     = 32;
    public const Telecine     = 33;
    public const Dvdscr       = 34;
    public const Regional     = 35;

    /**
     * Dieselbe Quelle, aber mit der tatsaechlichen Aufloesung.
     *
     * Gebraucht, wenn ffprobe etwas anderes sagt als der Dateiname. Die Quelle
     * bleibt: ob etwas von einer Bluray oder aus dem Netz stammt, sieht man der
     * Datei nicht an, dem Namen dagegen schon. Ist die Quelle unbekannt, wird
     * WEBDL angenommen — das ist heute der Regelfall und die vorsichtigere
     * Annahme, weil es niedriger eingestuft ist als Bluray.
     */
    public static function mitAufloesung(int $bisher, int $hoehe): int
    {
        $gruppe = match (true) {
            in_array($bisher, [self::Bluray480p, self::Bluray576p, self::Bluray720p,
                               self::Bluray1080p, self::Bluray2160p], true) => 'bluray',
            in_array($bisher, [self::Remux1080p, self::Remux2160p], true)   => 'remux',
            in_array($bisher, [self::Webrip480p, self::Webrip720p,
                               self::Webrip1080p, self::Webrip2160p], true) => 'webrip',
            in_array($bisher, [self::Hdtv720p, self::Hdtv1080p, self::Hdtv2160p], true) => 'hdtv',
            // Auch DVD und SDTV bleiben, wie sie sind: eine DVD ist eine DVD,
            // selbst wenn die Datei hochskaliert 1080 Zeilen hat.
            in_array($bisher, [self::Dvd, self::DvdR, self::Sdtv, self::BrDisk,
                               self::RawHd], true) => 'unveraendert',
            default => 'webdl',
        };

        if ($gruppe === 'unveraendert') {
            return $bisher;
        }

        return match ($gruppe) {
            'bluray' => match (true) {
                $hoehe >= 2160 => self::Bluray2160p,
                $hoehe >= 1080 => self::Bluray1080p,
                $hoehe >= 720  => self::Bluray720p,
                $hoehe >= 576  => self::Bluray576p,
                default        => self::Bluray480p,
            },
            'remux'  => $hoehe >= 2160 ? self::Remux2160p : self::Remux1080p,
            'webrip' => match (true) {
                $hoehe >= 2160 => self::Webrip2160p,
                $hoehe >= 1080 => self::Webrip1080p,
                $hoehe >= 720  => self::Webrip720p,
                default        => self::Webrip480p,
            },
            'hdtv'   => match (true) {
                $hoehe >= 2160 => self::Hdtv2160p,
                $hoehe >= 1080 => self::Hdtv1080p,
                default        => self::Hdtv720p,
            },
            default  => match (true) {
                $hoehe >= 2160 => self::Webdl2160p,
                $hoehe >= 1080 => self::Webdl1080p,
                $hoehe >= 720  => self::Webdl720p,
                default        => self::Webdl480p,
            },
        };
    }
}
