<?php

declare(strict_types=1);

namespace SageConnector\Shopify\Http;

/**
 * Couche HTTP minimale (cURL en production, faux serveur dans les tests).
 * Doit lever une RuntimeException en cas d'erreur réseau (timeout, DNS, SSL…).
 */
interface HttpTransport
{
    /** @param array<string, string> $headers */
    public function send(string $method, string $url, array $headers, ?string $body): HttpResponse;
}
