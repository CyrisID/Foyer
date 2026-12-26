<?php

declare(strict_types=1);

namespace App\Download;

use App\Core\HttpClientInterface;

/**
 * Erzeugt aus einer Zeile der Tabelle download_client den passenden Client.
 * Nur Usenet: SABnzbd und NZBGet.
 */
final class DownloadClientFactory
{
    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /** @param array<string, mixed> $row */
    public function create(array $row): DownloadClientInterface
    {
        $settings = json_decode((string) $row['settings'], true) ?: [];

        return match ((string) $row['implementation']) {
            'sabnzbd' => new SabnzbdClient($this->http, $settings),
            'nzbget'  => new NzbgetClient($this->http, $settings),
            default   => throw new \RuntimeException(
                "Unbekannter Download-Client: {$row['implementation']}"
            ),
        };
    }
}
