<?php

declare(strict_types=1);

namespace App\Metadata;

use App\Domain\MediaType;

/**
 * Eine Quelle fuer Metadaten.
 *
 * Foyer bindet sich nicht an einen Anbieter. Die Kennungen sind deshalb
 * Zeichenketten und keine Zahlen: TMDB nummeriert, OMDb benutzt die
 * IMDb-Kennung wie "tt0111161". Welche Quelle einen Eintrag geliefert hat,
 * steht in media_item.metadata_source, ihre Kennung in metadata_id.
 */
interface MetadataProvider
{
    /** Der kurze Name, unter dem die Quelle gespeichert wird. */
    public static function schluessel(): string;

    /**
     * Sucht nach Titel.
     *
     * $auchKatalog sagt, dass auch Titel gefunden werden sollen, die noch
     * nicht im Bestand sind. Beim Abgleich vorhandener Dateien ist das
     * unnoetig und kostet nur Abfragen; beim Beantragen ist es der ganze
     * Zweck. Quellen, die ohnehin einen weltweiten Katalog abfragen, ignorieren
     * den Hinweis.
     *
     * @return list<SearchHit>
     */
    public function search(string $query, ?int $year = null, ?MediaType $type = null, bool $auchKatalog = false): array;

    /** Vollstaendige Angaben zu einem Film. */
    public function movie(string $id): ItemMetadata;

    /** Vollstaendige Angaben zu einer Serie. */
    public function series(string $id): ItemMetadata;

    /**
     * Staffeln und Folgen einer Serie.
     *
     * @return list<SeasonMetadata>
     */
    public function seasons(string $id): array;

    /** Prueft Erreichbarkeit und Zugangsdaten. Gibt eine lesbare Meldung zurueck. */
    public function test(): string;

    /** Vollstaendige Adresse zu einem Bildpfad, oder null. */
    public function bildUrl(?string $pfad, string $groesse = 'w500'): ?string;
}
