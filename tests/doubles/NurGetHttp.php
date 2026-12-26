<?php

declare(strict_types=1);

namespace App\Testing;

use App\Core\HttpClientInterface;
use App\Core\HttpResponse;

/**
 * Grundlage der Doppel, die nur GET beantworten. POST lehnen sie ab, wie es
 * ein Indexer oder TMDB auch täte.
 */
abstract class NurGetHttp implements HttpClientInterface
{
    public function postForm(string $url, array $query, array|string $fields, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '', 'text/plain');
    }

    public function postJson(string $url, array $payload, array $headers = []): HttpResponse
    {
        return new HttpResponse(405, '', 'text/plain');
    }
}
